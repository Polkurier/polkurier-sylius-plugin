<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentCancelled;
use Polkurier\SyliusPlugin\Application\Port\OrderCancellation;
use Polkurier\SyliusPlugin\Application\Port\Query\CancellationTarget;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfile;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfileGuard;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin "cancel the Polkurier order" action (R6b, ADR-0013 D4, G1–G4, G8–G11, G15).
 *
 * Lives in the Application layer between the Sylius admin POST action and the OrderCancellation port. It takes the
 * same per-shipment lock as CreateShipment, ReconcileShipment and ReleaseShipment. Guards refuse without recording
 * or sending anything: the lock, a `created` row with the posted external_order_id, the admin's confirmation, a
 * valid order number and a profile that still points to the host, account and transport of the create attempt
 * (RecordedProfileGuard). The intent is then recorded through ShipmentCancellationStore::begin() before exactly
 * one `cancel_order` call, whose outcome is classified without reading API texts (G4): a confirmed cancellation
 * moves the order to history and clears our waybill from the Sylius tracking code (CancelledOrderTracking); a
 * failure that proves nothing changed returns the row to `created`; anything else leaves it `cancel_unknown` for
 * CheckCancellation or ResolveCancellation. Neither the Sylius order state nor the submission switch is consulted
 * (G8, G9). Logs (channel `polkurier`) carry ids, the order number and the error taxonomy; never recipient data,
 * the description, API texts or credentials. A confirmed cancellation is announced as ShipmentCancelled (origin
 * `admin`) through ShipmentEvents after the lock is released (ARCH-12).
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id: int, external_order_id: string, exception_class?: string}
 *
 * @internal
 */
final class CancelShipment
{
    private readonly RecordedProfileGuard $guard;

    /**
     * @param bool           $simulated whether the transport is `mock`; an order created by another transport is not cancelled
     * @param ShipmentEvents $events    receives ShipmentCancelled after a recorded cancellation (ARCH-12); no-op by default
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        private readonly OrderCancellation $cancellation,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentCancellationStore $cancellations,
        private readonly CancelledOrderTracking $tracking,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly ShipmentEvents $events = new NullShipmentEvents(),
    ) {
        $this->guard = new RecordedProfileGuard($profileProvider, $submissions, $simulated);
    }

    /**
     * Cancels the shipment's created Polkurier order, or explains why it did not.
     *
     * Never throws for API, transport, configuration or storage failures: a failed write of the outcome is logged
     * as critical and reported as Unknown (the row stays `cancelling` and reads as `cancel_unknown` after
     * ShipmentRecord::STALE_AFTER_SECONDS).
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $channelCode           channel of the order, whose profile for the recorded environment is used
     * @param string   $postedExternalOrderId external_order_id the admin saw on the confirm page; must still be the row's
     * @param bool     $confirmed             the admin ticked the confirmation
     * @param int|null $adminUserId           Sylius admin who confirmed, recorded on the attempt (D17)
     *
     * @return CancelReport outcome, refusal or sanitized failure, the order number and the effect on the tracking code
     */
    public function __invoke(int $shipmentId, string $channelCode, string $postedExternalOrderId, bool $confirmed, ?int $adminUserId): CancelReport
    {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
            'shipment_id' => $shipmentId,
            'external_order_id' => $postedExternalOrderId,
        ];

        $lock = ShipmentLocks::operation($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(CancelRefusal::Busy, $log);
        }

        try {
            $report = $this->guardedCancel($shipmentId, $channelCode, $postedExternalOrderId, $confirmed, $adminUserId, $log);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id'], $shipmentId);
        }

        // Cancelled only after settleCancelled() succeeded for the row with the posted external_order_id.
        if (CancelOutcome::Cancelled === $report->outcome && null !== $report->environment) {
            $this->events->publish(new ShipmentCancelled(
                $shipmentId,
                $postedExternalOrderId,
                $report->orderNumber,
                $report->environment->value,
                $report->simulated,
                ShipmentCancelled::ORIGIN_ADMIN,
                $report->detached,
                $report->correlationId,
                $this->clock->now(),
            ));
        }

        return $report;
    }

    /**
     * @param LogContext $log
     */
    private function guardedCancel(int $shipmentId, string $channelCode, string $postedExternalOrderId, bool $confirmed, ?int $adminUserId, array $log): CancelReport
    {
        $now = $this->clock->now();
        $record = $this->submissions->lookupOrder($shipmentId, $postedExternalOrderId);
        if (null === $record ||
            ShipmentRecord::STATE_CREATED !== $record->effectiveState($now)) {
            return $this->refused(CancelRefusal::NotCreated, $log);
        }
        $log['environment'] = $record->environment->value;

        if (!$confirmed) {
            return $this->refused(CancelRefusal::NotConfirmed, $log, $record);
        }

        $target = $this->target($record);
        if (null === $target) {
            return $this->refused(CancelRefusal::NotCreated, $log, $record);
        }

        $recorded = $this->guard->profileFor($record, $channelCode);
        if (null === $recorded) {
            return $this->refused(CancelRefusal::Mismatch, $log, $record);
        }
        $log['host'] = $recorded->host;

        try {
            $this->cancellations->begin(new CancellationClaim(
                $shipmentId,
                $record->externalOrderId,
                $record->version,
                $record->environment,
                $recorded->host,
                $recorded->accountKey,
                $log['correlation_id'],
                $adminUserId,
                $this->simulated,
                $now,
            ));
        } catch (SubmissionConflictException) {
            return $this->refused(CancelRefusal::Conflict, $log, $record);
        }

        return $this->send($recorded, $target, $record, $log);
    }

    /**
     * Sends the recorded cancellation exactly once and records its outcome by the strict rule G4.
     *
     * @param LogContext $log
     */
    private function send(RecordedProfile $recorded, CancellationTarget $target, ShipmentRecord $record, array $log): CancelReport
    {
        try {
            $this->cancellation->cancel($recorded->profile, $target, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            $failure = AttemptFailure::fromException($exception);
            $outcome = match (true) {
                !$failure->requestSent => CancelOutcome::NotSent,
                !$failure->mayHaveBeenApplied => CancelOutcome::Rejected,
                default => CancelOutcome::Unknown,
            };

            return $this->settleFailure($outcome, $failure, $record, $log);
        } catch (\Throwable $exception) {
            // Whatever broke after the intent record, the request may have left and cancelled the order. Class only.
            $log['exception_class'] = get_debug_type($exception);
            $failure = new AttemptFailure(ApiErrorCategory::Unknown, requestSent: true, mayHaveBeenApplied: true);

            return $this->settleFailure(CancelOutcome::Unknown, $failure, $record, $log);
        }

        $now = $this->clock->now();

        try {
            $this->cancellations->settleCancelled($record->shipmentId, $record->externalOrderId, $now);
        } catch (\Throwable $exception) {
            // Polkurier cancelled the order but the row stays `cancelling`; it reads as `cancel_unknown` later.
            $this->recordingFailed(CancelOutcome::Cancelled, $log, $exception);

            return $this->failed(
                CancelOutcome::Unknown,
                new AttemptFailure(ApiErrorCategory::Unknown, requestSent: true, mayHaveBeenApplied: true),
                $record,
                $log,
            );
        }

        $tracking = $this->tracking->clear($record, $now, $log['correlation_id']);
        $report = new CancelReport(
            CancelOutcome::Cancelled,
            $log['correlation_id'],
            environment: $record->environment,
            simulated: $record->simulated,
            orderNumber: $target->orderNumber,
            tracking: $tracking,
            detached: $record->detached,
        );
        $this->logger->info('Polkurier order cancelled.', $this->context($report, $log) + ['tracking' => $tracking?->value]);

        return $report;
    }

    /**
     * @param LogContext $log
     */
    private function settleFailure(CancelOutcome $outcome, AttemptFailure $failure, ShipmentRecord $record, array $log): CancelReport
    {
        $now = $this->clock->now();

        try {
            match ($outcome) {
                CancelOutcome::NotSent => $this->cancellations->settleNotCancelled($record->shipmentId, $record->externalOrderId, AttemptResult::NotSent, $failure, $now),
                CancelOutcome::Rejected => $this->cancellations->settleNotCancelled($record->shipmentId, $record->externalOrderId, AttemptResult::Rejected, $failure, $now),
                default => $this->cancellations->settleUnknown($record->shipmentId, $record->externalOrderId, $failure, $now),
            };
        } catch (\Throwable $exception) {
            // The row stays `cancelling` and reads as `cancel_unknown` after ShipmentRecord::STALE_AFTER_SECONDS.
            $this->recordingFailed($outcome, $log, $exception);
            $outcome = CancelOutcome::Unknown;
        }

        return $this->failed($outcome, $failure, $record, $log);
    }

    /**
     * @param LogContext $log
     */
    private function failed(CancelOutcome $outcome, AttemptFailure $failure, ShipmentRecord $record, array $log): CancelReport
    {
        $report = new CancelReport(
            $outcome,
            $log['correlation_id'],
            failure: $failure,
            environment: $record->environment,
            simulated: $record->simulated,
            orderNumber: $record->orderNumber,
        );
        $this->logger->warning('Polkurier order cancellation failed.', $this->context($report, $log));

        return $report;
    }

    /**
     * The order to cancel, or null when the row has no order number of a valid shape.
     */
    private function target(ShipmentRecord $record): ?CancellationTarget
    {
        if (null === $record->orderNumber) {
            return null;
        }
        $description = $record->requestSnapshot['description'] ?? '';

        try {
            return new CancellationTarget($record->orderNumber, \is_string($description) ? $description : '');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param LogContext $log
     */
    private function recordingFailed(CancelOutcome $outcome, array $log, \Throwable $exception): void
    {
        // Ids only: a storage exception's message may quote the bound values.
        $this->logger->critical('Polkurier order cancellation outcome could not be recorded.', [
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
    private function refused(CancelRefusal $refusal, array $log, ?ShipmentRecord $record = null): CancelReport
    {
        $report = CancelReport::refused($refusal, $log['correlation_id'], $record?->environment, $record?->orderNumber);
        $this->logger->info('Polkurier order cancellation refused.', $this->context($report, $log));

        return $report;
    }

    /**
     * @param LogContext $log
     *
     * @return array<string, scalar|null>
     */
    private function context(CancelReport $report, array $log): array
    {
        return $log + [
            'outcome' => $report->outcome->value,
            'refusal' => $report->refusal?->value,
            'category' => $report->failure?->category->value,
            'api_error_code' => $report->failure?->apiErrorCode,
            'api_status_code' => $report->failure?->apiStatusCode,
            'simulated' => $report->simulated,
            'order_number' => $report->orderNumber,
        ];
    }
}
