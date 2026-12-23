<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentCreated;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\Query\OrderLookupCriteria;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrders;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin "check in Polkurier" action (R6 S3, ADR-0013 D3, decisions E1–E5, E8, E9, E11):
 * looks up, with one `get_orders` call, whether the `create_order` attempt of an `unknown` shipment created an order.
 *
 * Lives in the Application layer between the Sylius admin POST action and the OrderQuery port. It takes the same
 * per-shipment lock as CreateShipment and ReleaseShipment, so a create, a check and a release never overlap. Guards
 * refuse without calling or recording anything: the lock, the row's effective state and posted external_order_id,
 * and the minimum interval between checks. The profile of the environment recorded on the shipment (never the
 * channel's active one) must still point to the host, account and transport of the `create_order` attempt
 * (RecordedProfileGuard, shared with the cancellation, status and label use cases); a
 * mismatch is recorded as a failed check without calling the API, because a lookup in another account would say
 * "not found" and could justify a wrong release. The answer is classified strictly: exactly one active order
 * matching the attempt marks the shipment `created`; more than one, a truncated page or an order of another service
 * is ambiguous; nothing found proves nothing. The submission switch and the editability of the Sylius order are
 * ignored (E11): the check only reads. Every check writes exactly one `get_orders` attempt row through
 * ShipmentSubmissionStore. Logs (channel `polkurier`) carry ids, counts and categories; order numbers only for a
 * reconciled or ambiguous outcome; never recipient data, API texts or credentials. A reconciled order is announced as
 * ShipmentCreated (`reconciled` true) through ShipmentEvents after the lock is released (ARCH-12).
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id: int, external_order_id: string, exception_class?: string}
 *
 * @internal
 */
final class ReconcileShipment
{
    /** Shortest time between two checks of one shipment (E9). */
    public const MIN_INTERVAL_SECONDS = 30;

    private readonly RecordedProfileGuard $guard;

    /**
     * @param bool           $simulated whether the transport is `mock`; a shipment created by another transport is not checked
     * @param ShipmentEvents $events    receives ShipmentCreated after a reconciled order (ARCH-12); no-op by default
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        private readonly OrderQuery $orderQuery,
        private readonly ShipmentSubmissionStore $store,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly ShipmentEvents $events = new NullShipmentEvents(),
    ) {
        $this->guard = new RecordedProfileGuard($profileProvider, $store, $simulated);
    }

    /**
     * Checks in Polkurier whether the unknown attempt of the shipment created an order, and records the check.
     *
     * Never throws for API, transport or configuration failures: they are reported as Failed and recorded. A lost
     * race on the write is reported as Refused (Conflict). Only another failure of the store's write propagates,
     * after a critical log line; the shipment then stays `unknown`.
     *
     * @param int         $shipmentId            Sylius shipment id
     * @param string      $channelCode           channel of the order, whose profile for the recorded environment is used
     * @param string      $postedExternalOrderId external_order_id the admin saw on the page; must still be the row's
     * @param int|null    $adminUserId           Sylius admin who asked for the check, recorded with it (D17)
     *
     * @return ReconcileReport outcome, sanitized failure, the order found or the ambiguous numbers, correlation id
     */
    public function __invoke(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId): ReconcileReport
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
            return $this->refused(ReconcileRefusal::Busy, $log);
        }

        try {
            $report = $this->guardedReconcile($shipmentId, $channelCode, $postedExternalOrderId, $adminUserId, $log);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id'], $shipmentId);
        }

        // Reconciled only after the guard matched the row's external_order_id to the posted one.
        if (ReconcileOutcome::Reconciled === $report->outcome && null !== $report->order && null !== $report->environment) {
            $this->events->publish(new ShipmentCreated(
                $shipmentId,
                $postedExternalOrderId,
                $report->order->orderNumber,
                $report->order->waybills,
                $report->environment->value,
                $report->simulated,
                true,
                $report->correlationId,
                $this->clock->now(),
            ));
        }

        return $report;
    }

    /**
     * @param LogContext $log
     */
    private function guardedReconcile(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId, array $log): ReconcileReport
    {
        $now = $this->clock->now();
        $record = $this->store->lookup($shipmentId)->record;
        if (null === $record ||
            ShipmentRecord::STATE_UNKNOWN !== $record->effectiveState($now) ||
            !hash_equals($record->externalOrderId, $postedExternalOrderId)) {
            return $this->refused(ReconcileRefusal::NotUnknown, $log);
        }
        $environment = $record->environment;
        $log['environment'] = $environment->value;

        $lastCheck = $this->store->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::GetOrders);
        if (null !== $lastCheck &&
            $now->getTimestamp() - ($lastCheck->finishedAt ?? $lastCheck->startedAt)->getTimestamp() < self::MIN_INTERVAL_SECONDS) {
            return $this->refused(ReconcileRefusal::TooSoon, $log, $record);
        }

        // The attempt's host, account and transport must be the profile's, else a lookup could miss an existing order (E8).
        $recorded = $this->guard->profileFor($record, $channelCode);
        if (null === $recorded) {
            $host = $this->store->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::CreateOrder)?->host ?? '';
            $log['host'] = '' === $host ? null : $host;

            return $this->mismatch($record, $host, null, $adminUserId, $now, $log);
        }
        $profile = $recorded->profile;
        $accountKey = $recorded->accountKey;
        $log['host'] = $recorded->host;

        try {
            $criteria = OrderLookupCriteria::forRecord($record);
        } catch (\InvalidArgumentException) {
            // A stored external_* pair that no longer has a valid shape cannot be looked up.
            return $this->mismatch($record, $recorded->host, $accountKey, $adminUserId, $now, $log);
        }

        return $this->check($profile, $accountKey, $criteria, $record, $adminUserId, $now, $log);
    }

    /**
     * Calls get_orders once, classifies the answer and records it.
     *
     * @param LogContext $log
     */
    private function check(
        ApiProfile $profile,
        string $accountKey,
        OrderLookupCriteria $criteria,
        ShipmentRecord $record,
        ?int $adminUserId,
        \DateTimeImmutable $startedAt,
        array $log,
    ): ReconcileReport {
        try {
            $found = $this->orderQuery->findByExternalIds($profile, $criteria, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            return $this->failed($record, $profile->getHost(), $accountKey, AttemptFailure::fromException($exception), $adminUserId, $startedAt, $log);
        } catch (\Throwable $exception) {
            // Class only: the message of a transport or SDK error may quote the request.
            $log['exception_class'] = get_debug_type($exception);

            return $this->failed($record, $profile->getHost(), $accountKey, new AttemptFailure(ApiErrorCategory::Unknown), $adminUserId, $startedAt, $log);
        }

        $classification = $this->classify($found, $criteria, $record);
        $simulated = $this->simulated || array_any($found->orders, static fn (FoundOrder $order): bool => $order->simulated);
        $attempt = new ReconciliationAttempt(
            $classification['result'],
            $record->environment,
            $profile->getHost(),
            $accountKey,
            $log['correlation_id'],
            null,
            $simulated,
            $adminUserId,
            $startedAt,
            $this->clock->now(),
        );

        $order = $classification['order']?->toSubmittedOrder();
        $written = $this->write($record, $attempt, $order, $log);
        if (null !== $written) {
            return $written;
        }

        $outcome = ReconcileOutcome::from($classification['result']->value);
        $report = new ReconcileReport(
            $outcome,
            $log['correlation_id'],
            order: $order,
            orderNumbers: ReconcileOutcome::Ambiguous === $outcome ? $classification['numbers'] : [],
            environment: $record->environment,
            simulated: $simulated,
        );

        $context = $this->context($report, $log) + $classification['counts'];
        if (null !== $order) {
            $context['order_number'] = $order->orderNumber;
            $context['waybills'] = \count($order->waybills);
        }
        if (ReconcileOutcome::Ambiguous === $outcome) {
            $context['order_numbers'] = implode(',', $report->orderNumbers);
            $this->logger->warning('Polkurier order check was ambiguous.', $context);
        } else {
            $this->logger->info('Polkurier order checked.', $context);
        }

        return $report;
    }

    /**
     * Strict reading of the get_orders answer (E2–E4): orders created before `date_from` are not this attempt's;
     * an order of another service, a truncated page or two active orders make the result ambiguous.
     *
     * @return array{result: AttemptResult, order: FoundOrder|null, numbers: list<string>, counts: array<string, int|bool>}
     */
    private function classify(FoundOrders $found, OrderLookupCriteria $criteria, ShipmentRecord $record): array
    {
        $dayStart = new \DateTimeImmutable($criteria->dateFrom() . ' 00:00:00', new \DateTimeZone('Europe/Warsaw'));

        $kept = [];
        $tooOld = 0;
        $otherService = 0;
        foreach ($found->orders as $order) {
            if (null !== $order->createdAt && $order->createdAt < $dayStart) {
                ++$tooOld;

                continue;
            }
            if (null !== $order->serviceCode && '' !== $order->serviceCode && $order->serviceCode !== $record->serviceCode) {
                ++$otherService;
            }
            $kept[] = $order;
        }

        $active = array_values(array_filter($kept, static fn (FoundOrder $order): bool => !$order->cancelled));
        $cancelled = \count($kept) - \count($active);
        $counts = [
            'found' => \count($found->orders),
            'active' => \count($active),
            'cancelled' => $cancelled,
            'older_than_date_from' => $tooOld,
            'other_service' => $otherService,
            'truncated' => $found->truncated,
        ];

        // Active orders first: they are the ones the admin has to look at in the panel.
        $numbers = array_values(array_unique(array_map(
            static fn (FoundOrder $order): string => $order->orderNumber,
            [...$active, ...array_filter($kept, static fn (FoundOrder $order): bool => $order->cancelled)],
        )));

        $result = match (true) {
            $otherService > 0, $found->truncated, \count($active) >= 2 => AttemptResult::Ambiguous,
            1 === \count($active) => AttemptResult::Reconciled,
            $cancelled > 0 => AttemptResult::FoundCancelled,
            default => AttemptResult::NotFound,
        };

        return [
            'result' => $result,
            'order' => AttemptResult::Reconciled === $result ? $active[0] : null,
            'numbers' => $numbers,
            'counts' => $counts,
        ];
    }

    /**
     * Records a check refused before the call because the profile no longer matches the attempt.
     *
     * @param LogContext $log
     */
    private function mismatch(ShipmentRecord $record, string $host, ?string $accountKey, ?int $adminUserId, \DateTimeImmutable $now, array $log): ReconcileReport
    {
        return $this->failed($record, $host, $accountKey, new AttemptFailure(ApiErrorCategory::Configuration), $adminUserId, $now, $log);
    }

    /**
     * @param LogContext $log
     */
    private function failed(
        ShipmentRecord $record,
        string $host,
        ?string $accountKey,
        AttemptFailure $failure,
        ?int $adminUserId,
        \DateTimeImmutable $startedAt,
        array $log,
    ): ReconcileReport {
        $attempt = new ReconciliationAttempt(
            AttemptResult::Failed,
            $record->environment,
            $host,
            $accountKey,
            $log['correlation_id'],
            $failure,
            $this->simulated,
            $adminUserId,
            $startedAt,
            $this->clock->now(),
        );

        $written = $this->write($record, $attempt, null, $log);
        if (null !== $written) {
            return $written;
        }

        $report = new ReconcileReport(ReconcileOutcome::Failed, $log['correlation_id'], failure: $failure, environment: $record->environment, simulated: $this->simulated);
        $this->logger->warning('Polkurier order check failed.', $this->context($report, $log));

        return $report;
    }

    /**
     * Writes the check once; returns the Conflict refusal when the row changed meanwhile, null when written.
     *
     * @param LogContext $log
     */
    private function write(ShipmentRecord $record, ReconciliationAttempt $attempt, ?SubmittedOrder $order, array $log): ?ReconcileReport
    {
        try {
            if (null !== $order) {
                $this->store->markReconciled($record->shipmentId, $record->externalOrderId, $order, $attempt);
            } else {
                $this->store->recordReconciliation($record->shipmentId, $record->externalOrderId, $attempt);
            }
        } catch (SubmissionConflictException) {
            return $this->refused(ReconcileRefusal::Conflict, $log, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier order check could not be recorded.', [
                'channel' => $log['channel'],
                'result' => $attempt->result->value,
                'exception_class' => get_debug_type($exception),
                'correlation_id' => $log['correlation_id'],
                'shipment_id' => $log['shipment_id'],
                'external_order_id' => $log['external_order_id'],
            ]);

            throw $exception;
        }

        return null;
    }

    /**
     * @param LogContext $log
     */
    private function refused(ReconcileRefusal $refusal, array $log, ?ShipmentRecord $record = null): ReconcileReport
    {
        $report = ReconcileReport::refused($refusal, $log['correlation_id'], $record?->environment);
        $this->logger->info('Polkurier order check refused.', $this->context($report, $log));

        return $report;
    }

    /**
     * @param LogContext $log
     *
     * @return array<string, scalar|null>
     */
    private function context(ReconcileReport $report, array $log): array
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
