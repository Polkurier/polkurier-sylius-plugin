<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentCancelled;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\Query\OrderLookupCriteria;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrders;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\ReconciliationAttempt;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfile;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfileGuard;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin "check the cancellation in Polkurier" action (R6b, ADR-0013 D4, G5, G6, G10, G11).
 *
 * Lives in the Application layer between the Sylius admin POST action and the OrderQuery port. It takes the same
 * per-shipment lock as CancelShipment and CreateShipment. Guards refuse without calling or recording anything: the
 * lock, a `cancel_unknown` row (or a stale `cancelling` one) with the posted external_order_id, and the minimum
 * interval since the last check and, on the http transport, since the cancel attempt (G6). A profile that no
 * longer points to the host, account and transport of the create attempt (RecordedProfileGuard) is recorded as a
 * failed check without calling the API, like ReconcileShipment. Otherwise one `get_orders` call looks the order up
 * by the create attempt's external_* pair and only the order with the recorded number counts: one cancelled order
 * moves it to history (and clears our waybill from the Sylius tracking code), one active order returns the row to
 * `created`, nothing found or more than one changes nothing. Every check writes exactly one `get_orders` row through
 * ShipmentCancellationStore::recordCheck(). Logs (channel `polkurier`) carry ids, counts, the order number and
 * categories; never recipient data, the description, API texts or credentials. An order found cancelled is announced as
 * ShipmentCancelled (origin `check`) through ShipmentEvents after the lock is released (ARCH-12).
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id: int, external_order_id: string, exception_class?: string}
 *
 * @internal
 */
final class CheckCancellation
{
    /** Shortest time between two checks, and between the cancel attempt and the first check on http (G6). */
    public const MIN_INTERVAL_SECONDS = 30;

    private readonly RecordedProfileGuard $guard;

    /**
     * @param bool           $simulated whether the transport is `mock`; an order created by another transport is not checked
     * @param ShipmentEvents $events    receives ShipmentCancelled after a recorded cancellation (ARCH-12); no-op by default
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        private readonly OrderQuery $orderQuery,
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
     * Looks up in Polkurier whether the unknown cancellation of the shipment's order happened, and records the check.
     *
     * Never throws for API, transport or configuration failures: they are reported as Failed and recorded. A lost
     * race on the write is reported as Refused (Conflict). Only another failure of the store's write propagates,
     * after a critical log line; the shipment then stays `cancel_unknown`.
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $channelCode           channel of the order, whose profile for the recorded environment is used
     * @param string   $postedExternalOrderId external_order_id the admin saw on the page; must still be the row's
     * @param int|null $adminUserId           Sylius admin who asked for the check, recorded with it (D17)
     *
     * @return CancellationCheckReport outcome, sanitized failure, order number and the effect on the tracking code
     */
    public function __invoke(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId): CancellationCheckReport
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
            return $this->refused(CancellationCheckRefusal::Busy, $log);
        }

        try {
            $report = $this->guardedCheck($shipmentId, $channelCode, $postedExternalOrderId, $adminUserId, $log);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id'], $shipmentId);
        }

        // Cancelled only after recordCheck() moved the row with the posted external_order_id to history.
        if (CancellationCheckOutcome::Cancelled === $report->outcome && null !== $report->environment) {
            $this->events->publish(new ShipmentCancelled(
                $shipmentId,
                $postedExternalOrderId,
                $report->orderNumber,
                $report->environment->value,
                $report->simulated,
                ShipmentCancelled::ORIGIN_CHECK,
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
    private function guardedCheck(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId, array $log): CancellationCheckReport
    {
        $now = $this->clock->now();
        $record = $this->submissions->lookupOrder($shipmentId, $postedExternalOrderId);
        if (null === $record ||
            ShipmentRecord::STATE_CANCEL_UNKNOWN !== $record->effectiveState($now)) {
            return $this->refused(CancellationCheckRefusal::NotCancelUnknown, $log);
        }
        $log['environment'] = $record->environment->value;

        if ($this->tooSoon($record, $now)) {
            return $this->refused(CancellationCheckRefusal::TooSoon, $log, $record);
        }

        $recorded = $this->guard->profileFor($record, $channelCode);
        if (null === $recorded || null === $record->orderNumber) {
            // Without a matching profile (or an order number) a lookup could say "not found" about an existing order.
            $host = $recorded?->host
                ?? $this->submissions->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::CreateOrder)?->host
                ?? '';
            $log['host'] = '' === $host ? null : $host;

            return $this->mismatch($record, $host, $recorded?->accountKey, $adminUserId, $now, $log);
        }
        $log['host'] = $recorded->host;

        try {
            $criteria = OrderLookupCriteria::forRecord($record);
        } catch (\InvalidArgumentException) {
            // A stored external_* pair that no longer has a valid shape cannot be looked up.
            return $this->mismatch($record, $recorded->host, $recorded->accountKey, $adminUserId, $now, $log);
        }

        return $this->check($recorded, $criteria, $record, $record->orderNumber, $adminUserId, $now, $log);
    }

    /**
     * G6: at least MIN_INTERVAL_SECONDS since the last check of the pair, and on the http transport since the
     * cancel attempt, which the service may still be processing.
     */
    private function tooSoon(ShipmentRecord $record, \DateTimeImmutable $now): bool
    {
        $lastCheck = $this->submissions->lastAttempt($record->shipmentId, $record->externalOrderId, AttemptOperation::GetOrders);
        if (null !== $lastCheck &&
            $now->getTimestamp() - ($lastCheck->finishedAt ?? $lastCheck->startedAt)->getTimestamp() < self::MIN_INTERVAL_SECONDS) {
            return true;
        }
        if ($this->simulated) {
            return false;
        }

        $lastCancel = $this->submissions->lastAttempt($record->shipmentId, $record->externalOrderId, AttemptOperation::CancelOrder);

        return null !== $lastCancel &&
            $now->getTimestamp() - ($lastCancel->finishedAt ?? $lastCancel->startedAt)->getTimestamp() < self::MIN_INTERVAL_SECONDS;
    }

    /**
     * Calls get_orders once, classifies the answer and records it.
     *
     * @param LogContext $log
     */
    private function check(
        RecordedProfile $recorded,
        OrderLookupCriteria $criteria,
        ShipmentRecord $record,
        string $orderNumber,
        ?int $adminUserId,
        \DateTimeImmutable $startedAt,
        array $log,
    ): CancellationCheckReport {
        try {
            $found = $this->orderQuery->findByExternalIds($recorded->profile, $criteria, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            return $this->failed($record, $recorded->host, $recorded->accountKey, AttemptFailure::fromException($exception), $adminUserId, $startedAt, $log);
        } catch (\Throwable $exception) {
            // Class only: the message of a transport or SDK error may quote the request.
            $log['exception_class'] = get_debug_type($exception);

            return $this->failed($record, $recorded->host, $recorded->accountKey, new AttemptFailure(ApiErrorCategory::Unknown), $adminUserId, $startedAt, $log);
        }

        $matching = array_values(array_filter($found->orders, static fn (FoundOrder $order): bool => $order->orderNumber === $orderNumber));
        $result = $this->classify($found, $matching);
        $simulated = $this->simulated || array_any($found->orders, static fn (FoundOrder $order): bool => $order->simulated);
        $finishedAt = $this->clock->now();
        $attempt = new ReconciliationAttempt(
            $result,
            $record->environment,
            $recorded->host,
            $recorded->accountKey,
            $log['correlation_id'],
            null,
            $simulated,
            $adminUserId,
            $startedAt,
            $finishedAt,
        );

        $written = $this->write($record, $attempt, $log);
        if (null !== $written) {
            return $written;
        }

        $outcome = match ($result) {
            AttemptResult::FoundCancelled => CancellationCheckOutcome::Cancelled,
            AttemptResult::StillActive => CancellationCheckOutcome::StillActive,
            AttemptResult::NotFound => CancellationCheckOutcome::NotFound,
            default => CancellationCheckOutcome::Ambiguous,
        };
        $tracking = CancellationCheckOutcome::Cancelled === $outcome ? $this->tracking->clear($record, $finishedAt, $log['correlation_id']) : null;

        $report = new CancellationCheckReport(
            $outcome,
            $log['correlation_id'],
            environment: $record->environment,
            simulated: $simulated,
            orderNumber: $orderNumber,
            tracking: $tracking,
            detached: $record->detached,
        );

        $context = $this->context($report, $log) + [
            'found' => \count($found->orders),
            'matching' => \count($matching),
            'truncated' => $found->truncated,
            'tracking' => $tracking?->value,
        ];
        if (CancellationCheckOutcome::Ambiguous === $outcome) {
            $this->logger->warning('Polkurier order cancellation check was ambiguous.', $context);
        } else {
            $this->logger->info('Polkurier order cancellation checked.', $context);
        }

        return $report;
    }

    /**
     * G5: only orders with the recorded number count; a truncated page or more than one of them is ambiguous.
     *
     * @param list<FoundOrder> $matching orders of the answer with the recorded order number
     */
    private function classify(FoundOrders $found, array $matching): AttemptResult
    {
        return match (true) {
            $found->truncated, \count($matching) > 1 => AttemptResult::Ambiguous,
            1 === \count($matching) => $matching[0]->cancelled ? AttemptResult::FoundCancelled : AttemptResult::StillActive,
            default => AttemptResult::NotFound,
        };
    }

    /**
     * Records a check refused before the call because the profile no longer matches the create attempt.
     *
     * @param LogContext $log
     */
    private function mismatch(ShipmentRecord $record, string $host, ?string $accountKey, ?int $adminUserId, \DateTimeImmutable $now, array $log): CancellationCheckReport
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
    ): CancellationCheckReport {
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

        $written = $this->write($record, $attempt, $log);
        if (null !== $written) {
            return $written;
        }

        $report = new CancellationCheckReport(
            CancellationCheckOutcome::Failed,
            $log['correlation_id'],
            failure: $failure,
            environment: $record->environment,
            simulated: $this->simulated,
            orderNumber: $record->orderNumber,
        );
        $this->logger->warning('Polkurier order cancellation check failed.', $this->context($report, $log));

        return $report;
    }

    /**
     * Writes the check once; returns the Conflict refusal when the row changed meanwhile, null when written.
     *
     * @param LogContext $log
     */
    private function write(ShipmentRecord $record, ReconciliationAttempt $attempt, array $log): ?CancellationCheckReport
    {
        try {
            $this->cancellations->recordCheck($record->shipmentId, $record->externalOrderId, $attempt);
        } catch (SubmissionConflictException) {
            return $this->refused(CancellationCheckRefusal::Conflict, $log, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier order cancellation check could not be recorded.', [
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
    private function refused(CancellationCheckRefusal $refusal, array $log, ?ShipmentRecord $record = null): CancellationCheckReport
    {
        $report = CancellationCheckReport::refused($refusal, $log['correlation_id'], $record?->environment);
        $this->logger->info('Polkurier order cancellation check refused.', $this->context($report, $log));

        return $report;
    }

    /**
     * @param LogContext $log
     *
     * @return array<string, scalar|null>
     */
    private function context(CancellationCheckReport $report, array $log): array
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
