<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentCreated;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\PickupWindows;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Use case behind the admin "create order in Polkurier" action (R6, ADR-0013): turns a confirmed,
 * sendable shipment draft into one `create_order` call and records its outcome.
 *
 * Lives in the Application layer between the Sylius admin POST action and the OrderSubmission port.
 * Guards come first and refuse without recording anything: the submission switch (D7, the only guard
 * for the http transport), a per-shipment lock (second line only), the draft state, the draft's errors,
 * the fingerprint of the request the admin confirmed, the set of other live orders an additional order was confirmed
 * against (AdditionalOrdersKey, ADR-0024), the channel profile, the transport and account the
 * admin confirmed (ConfirmationTarget, SEC-2), a fresh check of the chosen courier pickup window and a fresh
 * read of the Sylius order and shipment states (ShipmentEligibilityReader, SEC-2), because the pickup check
 * may take up to 55 s. Then ShipmentSubmissionStore::claim() records the intent in the database
 * (the real arbiter of "one attempt per shipment") and the request is sent exactly once, never retried.
 * The outcome is classified by the strict rule D8: only a failure before sending or the service's
 * VALIDATION_ERROR returns the shipment to its draft; anything else after sending leaves it `unknown`
 * until reconciliation. Logs (channel `polkurier`) carry ids, codes and categories, never the request,
 * recipient data, API texts or credentials. A recorded order is announced as ShipmentCreated through ShipmentEvents after
 * the lock is released (ARCH-12); an order whose result could not be stored is announced by ReconcileShipment instead.
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, service: string, correlation_id: string, shipment_id: int, external_order_id: string|null, exception_class?: string}
 *
 * @internal
 */
final class CreateShipment
{
    /**
     * @param bool           $enabled       `polkurier_sylius.order_submission.enabled` (D7)
     * @param string         $applicationId `polkurier_sylius.order_submission.application_id`, sent as external_application_id
     * @param bool           $simulated     whether the transport is `mock`, so the order would be simulated
     * @param ShipmentEvents $events        receives ShipmentCreated after a recorded order (ARCH-12); no-op by default
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly OrderSubmission $submission,
        private readonly ShipmentSubmissionStore $store,
        private readonly ShipmentEligibilityReader $eligibility,
        private readonly PickupWindows $pickupWindows,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $enabled,
        private readonly string $applicationId,
        private readonly bool $simulated,
        private readonly ShipmentEvents $events = new NullShipmentEvents(),
    ) {
    }

    /**
     * Creates the Polkurier order of the draft, or explains why it did not.
     *
     * Never throws for API, transport, configuration or recording failures after the claim: they are
     * reported (Unknown whenever the order may exist). Only a failure of the claim's own write other
     * than a lost race propagates; nothing was sent then.
     *
     * @param ShipmentDraft              $draft        draft built by PrepareShipmentDraft for the shipment
     * @param string                     $channelCode  channel of the order, whose active profile is used
     * @param CreateShipmentConfirmation $confirmation fingerprint, target key and acknowledgement posted from the confirmation page
     * @param int|null                   $adminUserId  Sylius admin who confirmed, recorded with the attempt (D17)
     *
     * @return CreateShipmentReport outcome, sanitized failure, order identifiers and correlation id
     */
    public function __invoke(ShipmentDraft $draft, string $channelCode, CreateShipmentConfirmation $confirmation, ?int $adminUserId): CreateShipmentReport
    {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'service' => $draft->request->getServiceCode(),
            'correlation_id' => CorrelationId::generate(),
            'shipment_id' => $draft->shipmentId,
            'external_order_id' => null,
        ];

        if (!$this->enabled) {
            return $this->refused(CreateShipmentRefusal::Disabled, $log);
        }

        $lock = ShipmentLocks::operation($this->lockFactory, $draft->shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(CreateShipmentRefusal::Busy, $log);
        }

        try {
            $report = $this->guardedCreate($draft, $channelCode, $confirmation, $adminUserId, $log, $lock);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id'], $draft->shipmentId);
        }

        $this->publishCreated($report, $draft->shipmentId);

        return $report;
    }

    /**
     * Announces a recorded order (ARCH-12), after the lock is released; an unsaved one waits for ReconcileShipment.
     */
    private function publishCreated(CreateShipmentReport $report, int $shipmentId): void
    {
        if (CreateShipmentOutcome::Created !== $report->outcome || $report->unsaved ||
            null === $report->order || null === $report->environment || null === $report->externalOrderId) {
            return;
        }

        $this->events->publish(new ShipmentCreated(
            $shipmentId,
            $report->externalOrderId,
            $report->order->orderNumber,
            $report->order->waybills,
            $report->environment->value,
            $report->simulated,
            false,
            $report->correlationId,
            $this->clock->now(),
        ));
    }

    /**
     * Runs the gates in their contractual order (pinned by CreateShipmentTest::testTheEarlierGateWins), then
     * claims and sends. Each gate group refuses without recording anything.
     *
     * @param LogContext $log
     */
    private function guardedCreate(ShipmentDraft $draft, string $channelCode, CreateShipmentConfirmation $confirmation, ?int $adminUserId, array $log, SharedLockInterface $lock): CreateShipmentReport
    {
        $fingerprint = '';
        $refusal = $this->draftGates($draft, $confirmation, $log, $fingerprint);
        if (null !== $refusal) {
            return $refusal;
        }

        $target = $this->confirmedTarget($channelCode, $confirmation, $log);
        if ($target instanceof CreateShipmentReport) {
            return $target;
        }
        [$profile, $environment] = $target;

        $refusal = $this->lateGates($profile, $draft, $confirmation, $log, $environment, $lock);
        if (null !== $refusal) {
            return $refusal;
        }

        return $this->claimAndSubmit($profile, $environment, $draft, $fingerprint, $adminUserId, $log);
    }

    /**
     * Gates on the draft and the confirmed request, before any configuration is read: draft state, draft errors,
     * request fingerprint, set of other live orders, unpaid acknowledgement.
     *
     * @param LogContext $log
     * @param string     $fingerprint set to the fingerprint of the request when the gates pass
     */
    private function draftGates(ShipmentDraft $draft, CreateShipmentConfirmation $confirmation, array $log, string &$fingerprint): ?CreateShipmentReport
    {
        // A blocked row (past draft, unreadable) counts as not a draft too (E10).
        if (!$this->store->lookup($draft->shipmentId)->isDraft()) {
            return $this->refused(CreateShipmentRefusal::NotDraft, $log);
        }
        if (!$draft->isSendable()) {
            return $this->refused(CreateShipmentRefusal::NotSendable, $log);
        }

        try {
            $fingerprint = RequestSnapshot::fingerprint($draft->request);
        } catch (\JsonException) {
            // Text that is not valid UTF-8 cannot be sent either.
            return $this->refused(CreateShipmentRefusal::NotSendable, $log);
        }
        if (!hash_equals($fingerprint, $confirmation->fingerprint)) {
            return $this->refused(CreateShipmentRefusal::Changed, $log);
        }
        // ADR-0024 invariant 2: beside other live orders a new one is created only when confirmed against exactly that set.
        $detached = $this->store->detachedOrdersOf($draft->shipmentId);
        if (!$detached->isEmpty() && !hash_equals(AdditionalOrdersKey::of($detached), $confirmation->additionalOrdersKey)) {
            return $this->refused(CreateShipmentRefusal::AdditionalNotAcknowledged, $log);
        }
        // An unpaid order without cash on delivery leaves only on an explicit acknowledgement: the courier collects nothing.
        if ($draft->isUnpaidWithoutCod() && !$confirmation->noCodAcknowledged) {
            return $this->refused(CreateShipmentRefusal::UnpaidNotAcknowledged, $log);
        }

        return null;
    }

    /**
     * Resolves the channel's active profile and checks it is the transport and account the admin confirmed (M-2, SEC-2).
     *
     * @param LogContext $log environment and host are filled in as they become known
     *
     * @return array{ApiProfile, ApiEnvironment}|CreateShipmentReport the profile with its environment, or the refusal
     */
    private function confirmedTarget(string $channelCode, CreateShipmentConfirmation $confirmation, array &$log): array|CreateShipmentReport
    {
        $environment = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
        } catch (PolkurierApiException $exception) {
            $log['environment'] = $environment?->value;

            return $this->refused(CreateShipmentRefusal::Configuration, $log, $environment, AttemptFailure::fromException($exception));
        }
        $log['environment'] = $environment->value;
        $log['host'] = $profile->getHost();

        // M-2: the order goes only to the transport and account shown on the confirmation page.
        if (!hash_equals(ConfirmationTarget::key($profile, $this->simulated), $confirmation->target)) {
            return $this->refused(CreateShipmentRefusal::AccountChanged, $log, $environment);
        }

        return [$profile, $environment];
    }

    /**
     * Gates after the target is known: the fresh pickup window check, the lock refresh and the fresh Sylius states.
     *
     * @param LogContext $log
     */
    private function lateGates(ApiProfile $profile, ShipmentDraft $draft, CreateShipmentConfirmation $confirmation, array $log, ApiEnvironment $environment, SharedLockInterface $lock): ?CreateShipmentReport
    {
        $pickupRefusal = $this->checkPickup($profile, $draft, $log, $environment);
        if (null !== $pickupRefusal) {
            return $pickupRefusal;
        }

        // ARCH-04: the pickup check may have used most of the lock's TTL; the order request needs a full one.
        try {
            $lock->refresh();
        } catch (LockException) {
            return $this->refused(CreateShipmentRefusal::Busy, $log, $environment);
        }

        // L-7: the Sylius states are read again after the (slow) pickup check, right before the claim.
        $eligibility = $this->eligibility->eligibility($draft->shipmentId);
        if (!$eligibility->isOpen()) {
            return $this->refused(CreateShipmentRefusal::NotEditable, $log, $environment);
        }
        if ($eligibility->isWarned() && !$confirmation->shippedAcknowledged) {
            return $this->refused(CreateShipmentRefusal::ShippedNotAcknowledged, $log, $environment);
        }

        return null;
    }

    /**
     * Generates the attempt identity, records the intent (claim) and sends the request.
     *
     * @param LogContext $log
     */
    private function claimAndSubmit(ApiProfile $profile, ApiEnvironment $environment, ShipmentDraft $draft, string $fingerprint, ?int $adminUserId, array $log): CreateShipmentReport
    {
        $request = $draft->request;

        try {
            $identity = SubmissionIdentity::generate($this->applicationId);
        } catch (\InvalidArgumentException) {
            return $this->refused(CreateShipmentRefusal::Configuration, $log, $environment, new AttemptFailure(ApiErrorCategory::Configuration));
        }
        $log['external_order_id'] = $identity->orderId;

        try {
            $this->store->claim(new SubmissionClaim(
                $draft->shipmentId,
                $draft->stored?->version,
                $environment,
                $profile->getHost(),
                $request->getServiceCode(),
                RequestSnapshot::of($request),
                $fingerprint,
                $identity,
                $log['correlation_id'],
                $adminUserId,
                $this->simulated,
                $this->clock->now(),
                SubmissionAccountKey::of($profile),
                self::sentPoint($draft),
            ));
        } catch (SubmissionConflictException) {
            return $this->refused(CreateShipmentRefusal::Conflict, $log, $environment);
        }

        return $this->submit($profile, $environment, $draft, $identity, $log);
    }

    /**
     * The pickup point the request sends the parcel to, frozen for the customer (ADR-0035 K17): the draft's point, but
     * only when the request really carries its id, so the stored point can never differ from what Polkurier received.
     */
    private static function sentPoint(ShipmentDraft $draft): ?PickupPoint
    {
        $point = $draft->recipientPoint;

        return null !== $point && $point->getId() === $draft->request->getRecipient()->getPointId() ? $point : null;
    }

    /**
     * Re-checks the chosen courier pickup window against the API: windows close during the day, and an
     * order naming a window that is gone would be rejected or picked up at another time.
     *
     * @param LogContext $log
     */
    private function checkPickup(ApiProfile $profile, ShipmentDraft $draft, array $log, ApiEnvironment $environment): ?CreateShipmentReport
    {
        $pickup = $draft->request->getPickup();
        if (null === $pickup || null === $pickup->date || $pickup->noCourierOrder) {
            return null;
        }

        try {
            $windows = $this->pickupWindows->list($profile, PickupWindowQuery::fromRequest($draft->request));
        } catch (PolkurierApiException $exception) {
            return $this->refused(CreateShipmentRefusal::PickupCheckFailed, $log, $environment, AttemptFailure::fromException($exception));
        } catch (InvalidShipmentRequestException) {
            return $this->refused(CreateShipmentRefusal::PickupCheckFailed, $log, $environment, AttemptFailure::localValidation());
        }

        if (!$windows->offers($pickup->date, $pickup->timeFrom, $pickup->timeTo)) {
            return $this->refused(CreateShipmentRefusal::PickupWindowGone, $log, $environment);
        }

        return null;
    }

    /**
     * Sends the claimed attempt exactly once and records its outcome by the strict rule D8.
     *
     * @param LogContext $log
     */
    private function submit(ApiProfile $profile, ApiEnvironment $environment, ShipmentDraft $draft, SubmissionIdentity $identity, array $log): CreateShipmentReport
    {
        try {
            $order = $this->submission->submit($profile, $draft->request, $identity, $log['correlation_id']);
        } catch (InvalidShipmentRequestException) {
            return $this->settleFailure(CreateShipmentOutcome::NotSent, AttemptFailure::localValidation(), $environment, $draft, $identity, $log);
        } catch (PolkurierApiException $exception) {
            $failure = AttemptFailure::fromException($exception);
            if ($exception instanceof BusinessRejectionException && null !== $exception->getReason()) {
                // ADR-0029: point the draft at the address the refusal is about; the values are compared, never stored.
                $failure = $failure->withFieldPaths(RefusalFieldResolver::resolve($exception->getReason(), $exception->getReasonParameters(), $draft->request));
            }
            $outcome = match (true) {
                $failure->mayHaveBeenApplied => CreateShipmentOutcome::Unknown,
                !$failure->requestSent => CreateShipmentOutcome::NotSent,
                default => CreateShipmentOutcome::Rejected,
            };

            return $this->settleFailure($outcome, $failure, $environment, $draft, $identity, $log);
        } catch (\Throwable $exception) {
            // Whatever broke after the claim, the request may have left: block until reconciliation. Class only.
            $log['exception_class'] = get_debug_type($exception);
            $failure = new AttemptFailure(ApiErrorCategory::Unknown, requestSent: true, mayHaveBeenApplied: true);

            return $this->settleFailure(CreateShipmentOutcome::Unknown, $failure, $environment, $draft, $identity, $log);
        }

        $unsaved = false;

        try {
            $this->store->markCreated($draft->shipmentId, $identity->orderId, $order, $this->clock->now());
        } catch (\Throwable $exception) {
            $unsaved = true;
            $this->recordingFailed(CreateShipmentOutcome::Created, $log, $exception);
        }

        $report = new CreateShipmentReport(
            CreateShipmentOutcome::Created,
            $log['correlation_id'],
            null,
            null,
            $order,
            $environment,
            $order->simulated || $this->simulated,
            $unsaved,
            $identity->orderId,
        );
        $this->logger->info('Polkurier order created.', $this->context($report, $log) + [
            'order_number' => $order->orderNumber,
            'waybills' => \count($order->waybills),
            'unsaved' => $unsaved,
        ]);

        return $report;
    }

    /**
     * @param LogContext $log
     */
    private function settleFailure(
        CreateShipmentOutcome $outcome,
        AttemptFailure $failure,
        ApiEnvironment $environment,
        ShipmentDraft $draft,
        SubmissionIdentity $identity,
        array $log,
    ): CreateShipmentReport {
        $now = $this->clock->now();

        try {
            match ($outcome) {
                CreateShipmentOutcome::NotSent => $this->store->returnToDraft($draft->shipmentId, $identity->orderId, AttemptResult::NotSent, $failure, $now),
                CreateShipmentOutcome::Rejected => $this->store->returnToDraft($draft->shipmentId, $identity->orderId, AttemptResult::Rejected, $failure, $now),
                default => $this->store->markUnknown($draft->shipmentId, $identity->orderId, $failure, $now),
            };
        } catch (\Throwable $exception) {
            // The row stays `submitting` and reads as `unknown` after ShipmentRecord::STALE_AFTER_SECONDS.
            $this->recordingFailed($outcome, $log, $exception);
            $outcome = CreateShipmentOutcome::Unknown;
        }

        $report = new CreateShipmentReport($outcome, $log['correlation_id'], null, $failure, null, $environment, $this->simulated);
        $this->logger->warning('Polkurier order creation failed.', $this->context($report, $log));

        return $report;
    }

    /**
     * @param LogContext $log
     */
    private function recordingFailed(CreateShipmentOutcome $outcome, array $log, \Throwable $exception): void
    {
        // Ids only: a storage exception's message may quote the bound values, the request snapshot included.
        $this->logger->critical('Polkurier order outcome could not be recorded.', [
            'channel' => $log['channel'],
            'outcome' => $outcome->value,
            'exception_class' => get_debug_type($exception),
            'correlation_id' => $log['correlation_id'],
            'shipment_id' => $log['shipment_id'],
            'external_order_id' => $log['external_order_id'],
        ]);
    }

    /**
     * @param LogContext $log
     */
    private function refused(
        CreateShipmentRefusal $refusal,
        array $log,
        ?ApiEnvironment $environment = null,
        ?AttemptFailure $failure = null,
    ): CreateShipmentReport {
        $report = new CreateShipmentReport(CreateShipmentOutcome::Refused, $log['correlation_id'], $refusal, $failure, null, $environment, $this->simulated);
        if (null === $failure) {
            $this->logger->info('Polkurier order creation refused.', $this->context($report, $log));
        } else {
            $this->logger->warning('Polkurier order creation refused.', $this->context($report, $log));
        }

        return $report;
    }

    /**
     * @param LogContext $log
     *
     * @return array<string, scalar|null>
     */
    private function context(CreateShipmentReport $report, array $log): array
    {
        return $log + [
            'outcome' => $report->outcome->value,
            'refusal' => $report->refusal?->value,
            'category' => $report->failure?->category->value,
            'api_error_code' => $report->failure?->apiErrorCode,
            'api_status_code' => $report->failure?->apiStatusCode,
            'simulated' => $report->simulated,
        ];
    }
}
