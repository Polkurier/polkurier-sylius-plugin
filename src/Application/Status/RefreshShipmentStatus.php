<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentStatusChanged;
use Polkurier\SyliusPlugin\Application\Port\OrderQuery;
use Polkurier\SyliusPlugin\Application\Port\Query\OrderLookupCriteria;
use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfile;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfileGuard;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin "refresh the status" action on the page of a created Polkurier order (R8, ADR-0016 Q5-Q7)
 * and behind each automatic check of the cron run (S5, DueStatusChecker).
 *
 * Lives in the Application layer between the Sylius admin POST action and the OrderQuery port, next to the automatic
 * checks that share its store (ShipmentStatusStore) and rules (StatusPollingPolicy). It takes the same per-shipment
 * lock as CreateShipment and CancelShipment without waiting. Guards refuse without calling or recording anything:
 * the lock, no live `created` order of this shipment with the posted external_order_id (its slot or a detached order,
 * ADR-0024; an id of another shipment's order is refused), and less than MIN_INTERVAL_SECONDS since the last manual
 * refresh of that order. A profile that no longer points to the host, account and transport of the create attempt
 * (RecordedProfileGuard; a simulated order is refreshed only on the mock transport, a real one only on http) is
 * recorded as a failed check without calling the API. Otherwise one `get_orders` call looks the order up by its
 * external_* pair, with the recorded order number, and only a single row with that number counts.
 *
 * Every refresh that got past the guards writes the status snapshot (or the failure) and one `status_sync` attempt
 * row in one transaction; the waybills, tracking URL and shipment code of the row go only into fields that are still
 * empty (R8 S4: a label generated after create_order), a different stored waybill is kept and logged, and then the row's tracking URL and shipment code are not stored
 * either (they describe the other parcel); the next automatic check follows StatusPollingPolicy from the order's creation time
 * (`resolved_at`, else `submitted_at`). A failure never restarts automatic checks that had already stopped. Logs
 * (channel `polkurier`) carry ids, the order number, the status code, categories and waybill numbers (the warning about a different
 * waybill, as in SyncShipmentTracking); never recipient data, the
 * description, API texts or credentials.
 *
 * The automatic check (checkDue) differs from the manual refresh in four ways only: instead of the 60 s wait it
 * requires the order to be still due under the lock, it asks the run's gate before calling the API, it writes no
 * audit row (ADR-0016 Q6), and a rate-limited call is not recorded as a failure of the order: the run stops the
 * host, and the order stays due for the next run.
 *
 * A stored status code that differs from the previous one is announced as ShipmentStatusChanged through ShipmentEvents
 * after the lock is released, for both triggers (ARCH-12); a listener runs inside the cron run, so it should be quick.
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id: int, external_order_id: string, trigger: string, exception_class?: string}
 *
 * @internal
 */
final class RefreshShipmentStatus implements DueStatusChecker
{
    /** Shortest time between two manual refreshes of one shipment (ADR-0016 Q5). */
    public const MIN_INTERVAL_SECONDS = 60;

    /** Value of the `trigger` log field for the admin button. */
    public const TRIGGER_MANUAL = 'manual';

    /** Value of the `trigger` log field for the cron run. */
    public const TRIGGER_AUTOMATIC = 'automatic';

    private readonly RecordedProfileGuard $guard;

    /**
     * @param bool           $simulated whether the transport is `mock`; an order created by another transport is not refreshed
     * @param ShipmentEvents $events    receives ShipmentStatusChanged after a stored change of the code (ARCH-12); no-op by default
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        private readonly OrderQuery $orderQuery,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentStatusStore $statuses,
        private readonly StatusPollingPolicy $policy,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly ShipmentEvents $events = new NullShipmentEvents(),
    ) {
        $this->guard = new RecordedProfileGuard($profileProvider, $submissions, $simulated);
    }

    /**
     * Reads the current status of the shipment's Polkurier order and stores it with the audit row of the refresh.
     *
     * Never throws for API, transport or configuration failures: they are reported and recorded as a failed check.
     * A lost race on the write is reported as Refused (Conflict). Only another failure of the store's write
     * propagates, after a critical log line; nothing is stored then.
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $channelCode           channel of the order, whose profile for the recorded environment is used
     * @param string   $postedExternalOrderId external_order_id the admin saw on the page; must still be the row's
     * @param int|null $adminUserId           Sylius admin who asked for the refresh, recorded with it
     *
     * @return StatusRefreshReport outcome, status read, whether it changed and the sanitized failure
     */
    public function __invoke(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId): StatusRefreshReport
    {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
            'shipment_id' => $shipmentId,
            'external_order_id' => $postedExternalOrderId,
            'trigger' => self::TRIGGER_MANUAL,
        ];

        return $this->locked($shipmentId, $log, fn (): StatusRefreshReport => $this->guardedRefresh($shipmentId, $channelCode, $postedExternalOrderId, $adminUserId, $log, null));
    }

    public function checkDue(DueStatusCheck $due, \Closure $mayCall): StatusRefreshReport
    {
        $log = [
            'channel' => $due->channelCode,
            'environment' => $due->environment->value,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
            'shipment_id' => $due->shipmentId,
            'external_order_id' => $due->externalOrderId,
            'trigger' => self::TRIGGER_AUTOMATIC,
        ];

        return $this->locked($due->shipmentId, $log, fn (): StatusRefreshReport => $this->guardedRefresh($due->shipmentId, $due->channelCode, $due->externalOrderId, null, $log, $mayCall));
    }

    /**
     * Runs $refresh under the shipment's lock, or refuses (Busy) when another operation holds it; a stored change of the
     * status code is published after the lock is released.
     *
     * @param LogContext                   $log
     * @param \Closure(): StatusRefreshReport $refresh
     */
    private function locked(int $shipmentId, array $log, \Closure $refresh): StatusRefreshReport
    {
        $lock = ShipmentLocks::operation($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(StatusRefreshRefusal::Busy, $log);
        }

        try {
            $report = $refresh();
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id'], $shipmentId);
        }

        // Refreshed only after recordStatus() stored the code for the row with this external_order_id.
        if (StatusRefreshOutcome::Refreshed === $report->outcome && $report->changed &&
            null !== $report->code && null !== $report->orderNumber && null !== $report->environment) {
            $this->events->publish(new ShipmentStatusChanged(
                $shipmentId,
                $log['external_order_id'],
                $report->orderNumber,
                $report->environment->value,
                $report->simulated,
                $report->previousCode,
                $report->code,
                self::TRIGGER_AUTOMATIC === $log['trigger'],
                $report->correlationId,
                $this->clock->now(),
            ));
        }

        return $report;
    }

    /**
     * @param LogContext                  $log
     * @param (\Closure(string): bool)|null $mayCall the run's gate for an automatic check; null for the manual refresh
     */
    private function guardedRefresh(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId, array $log, ?\Closure $mayCall): StatusRefreshReport
    {
        $now = $this->clock->now();
        // Addressed by the pair (shipment, external_order_id): the slot's order or a detached one of this shipment.
        $record = $this->submissions->lookupOrder($shipmentId, $postedExternalOrderId);
        if (null === $record || ShipmentRecord::STATE_CREATED !== $record->effectiveState($now)) {
            return $this->refused(StatusRefreshRefusal::NotCreated, $log);
        }
        $log['environment'] = $record->environment->value;

        if (null === $mayCall) {
            $last = $this->submissions->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::StatusSync);
            if (null !== $last && $now->getTimestamp() - ($last->finishedAt ?? $last->startedAt)->getTimestamp() < self::MIN_INTERVAL_SECONDS) {
                return $this->refused(StatusRefreshRefusal::TooSoon, $log, $record);
            }
        } elseif (null === $record->status->nextCheckAt || $record->status->nextCheckAt > $now) {
            // Checked meanwhile (a manual refresh or another run), or its automatic checks stopped.
            return $this->refused(StatusRefreshRefusal::NotDue, $log, $record);
        }

        $recorded = $this->guard->profileFor($record, $channelCode);
        if (null === $recorded || null === $record->orderNumber) {
            // Without a matching profile (or an order number) a lookup could read another account's order or none.
            $host = $recorded?->host
                ?? $this->submissions->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::CreateOrder)?->host
                ?? '';
            $log['host'] = '' === $host ? null : $host;

            return $this->failed($record, $host, $recorded?->accountKey, StatusCheckFailure::ProfileMismatch, new AttemptFailure(ApiErrorCategory::Configuration), $adminUserId, $now, $log);
        }
        $log['host'] = $recorded->host;

        try {
            $criteria = OrderLookupCriteria::forRecord($record, $record->orderNumber);
        } catch (\InvalidArgumentException) {
            // A stored external_* pair that no longer has a valid shape cannot be looked up.
            return $this->failed($record, $recorded->host, $recorded->accountKey, StatusCheckFailure::Configuration, new AttemptFailure(ApiErrorCategory::Configuration), $adminUserId, $now, $log);
        }

        if (null !== $mayCall && !$mayCall($recorded->host)) {
            return $this->refused(StatusRefreshRefusal::Stopped, $log, $record);
        }

        return $this->refresh($recorded, $criteria, $record, $record->orderNumber, $adminUserId, $now, $log);
    }

    /**
     * Calls get_orders once, picks the order with the recorded number and records what it found.
     *
     * @param LogContext $log
     */
    private function refresh(
        RecordedProfile $recorded,
        OrderLookupCriteria $criteria,
        ShipmentRecord $record,
        string $orderNumber,
        ?int $adminUserId,
        \DateTimeImmutable $startedAt,
        array $log,
    ): StatusRefreshReport {
        try {
            $found = $this->orderQuery->findByExternalIds($recorded->profile, $criteria, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            $failure = AttemptFailure::fromException($exception);

            return $this->failed($record, $recorded->host, $recorded->accountKey, StatusCheckFailure::fromApiErrorCategory($failure->category), $failure, $adminUserId, $startedAt, $log);
        } catch (\Throwable $exception) {
            // Class only: the message of a transport or SDK error may quote the request.
            $log['exception_class'] = get_debug_type($exception);

            return $this->failed($record, $recorded->host, $recorded->accountKey, StatusCheckFailure::Unknown, new AttemptFailure(ApiErrorCategory::Unknown), $adminUserId, $startedAt, $log);
        }

        $matching = array_values(array_filter($found->orders, static fn (FoundOrder $order): bool => $order->orderNumber === $orderNumber));
        $simulated = $this->simulated || array_any($found->orders, static fn (FoundOrder $order): bool => $order->simulated);
        $finishedAt = $this->clock->now();
        $context = ['found' => \count($found->orders), 'matching' => \count($matching), 'truncated' => $found->truncated];

        if (1 !== \count($matching)) {
            [$result, $failure] = [] === $found->orders
                ? [AttemptResult::NotFound, StatusCheckFailure::NotFound]
                : [AttemptResult::Ambiguous, StatusCheckFailure::OrderMismatch];
            $attempt = $this->attempt($record, $result, $recorded->host, $recorded->accountKey, null, $simulated, $adminUserId, $startedAt, $finishedAt, $log);

            return $this->recordFailure($record, $failure, $attempt, $finishedAt, $log, $context);
        }

        $storedWaybill = $record->waybills[0] ?? null;
        $observation = StatusObservation::fromFoundOrder($matching[0], $finishedAt);
        $readWaybill = $observation->defaultWaybill();
        $observation = $observation->forStoredWaybill($storedWaybill);
        $attempt = $this->attempt($record, AttemptResult::Refreshed, $recorded->host, $recorded->accountKey, null, $simulated, $adminUserId, $startedAt, $finishedAt, $log);
        $nextCheckAt = $this->policy->nextCheckAfter($observation, $record->status, self::createdAt($record));

        $written = $this->write($record, $attempt, $log, fn () => $this->statuses->recordStatus($record->shipmentId, $record->externalOrderId, $observation, $nextCheckAt, self::audit($attempt, $log)));
        if (null !== $written) {
            return $written;
        }

        $report = new StatusRefreshReport(
            StatusRefreshOutcome::Refreshed,
            $log['correlation_id'],
            environment: $record->environment,
            simulated: $simulated,
            orderNumber: $orderNumber,
            code: $observation->code,
            changed: $observation->code !== $record->status->code,
            waybillFilled: null === $storedWaybill && null !== $readWaybill,
            host: $log['host'],
            previousCode: $record->status->code,
        );
        $this->logger->info('Polkurier order status refreshed.', $this->context($report, $log) + $context + [
            'previous_code' => $record->status->code,
            'next_check_at' => $nextCheckAt?->format(\DATE_ATOM),
            'waybill_filled' => $report->waybillFilled,
        ]);
        if (null !== $storedWaybill && null !== $readWaybill && $storedWaybill !== $readWaybill) {
            // ADR-0016 "Tracking": a different, non-empty waybill is never overwritten, only reported.
            $this->logger->warning('Polkurier order waybill differs from the stored one; the stored one is kept.', $log + [
                'order_number' => $orderNumber,
                'stored_waybill' => $storedWaybill,
                'read_waybill' => $readWaybill,
            ]);
        }

        return $report;
    }

    /**
     * Records a refresh that ended without a usable status: refused profile, failed call or no matching row.
     *
     * @param LogContext $log
     */
    private function failed(
        ShipmentRecord $record,
        string $host,
        ?string $accountKey,
        StatusCheckFailure $failure,
        AttemptFailure $attemptFailure,
        ?int $adminUserId,
        \DateTimeImmutable $startedAt,
        array $log,
    ): StatusRefreshReport {
        $finishedAt = $this->clock->now();
        $attempt = $this->attempt($record, AttemptResult::Failed, $host, $accountKey, $attemptFailure, $this->simulated, $adminUserId, $startedAt, $finishedAt, $log);

        return $this->recordFailure($record, $failure, $attempt, $finishedAt, $log, [
            'api_error_code' => $attemptFailure->apiErrorCode,
            'api_status_code' => $attemptFailure->apiStatusCode,
        ]);
    }

    /**
     * @param LogContext                 $log
     * @param array<string, scalar|null> $context extra log fields
     */
    private function recordFailure(ShipmentRecord $record, StatusCheckFailure $failure, StatusRefreshAttempt $attempt, \DateTimeImmutable $at, array $log, array $context): StatusRefreshReport
    {
        // A refresh never restarts automatic checks that already stopped (delivered, cancelled, too old, too many failures).
        $nextCheckAt = $record->status->isPolled()
            ? $this->policy->nextCheckAfterFailure($record->status->failures + 1, $at, self::createdAt($record), $record->status->status())
            : null;

        // The cron run stops the host after a rate limit; the order is not to blame and stays due for the next run.
        $deferred = self::TRIGGER_AUTOMATIC === $log['trigger'] && StatusCheckFailure::RateLimited === $failure;
        if (!$deferred) {
            $written = $this->write($record, $attempt, $log, fn () => $this->statuses->recordStatusFailure($record->shipmentId, $record->externalOrderId, $failure, $nextCheckAt, self::audit($attempt, $log)));
            if (null !== $written) {
                return $written;
            }
        }

        $outcome = match ($failure) {
            StatusCheckFailure::NotFound => StatusRefreshOutcome::NotFound,
            StatusCheckFailure::OrderMismatch => StatusRefreshOutcome::OrderMismatch,
            default => StatusRefreshOutcome::Failed,
        };
        $report = new StatusRefreshReport(
            $outcome,
            $log['correlation_id'],
            failure: $failure,
            environment: $record->environment,
            simulated: $attempt->simulated,
            orderNumber: $record->orderNumber,
            host: $log['host'],
        );
        if ($deferred) {
            $this->logger->warning('Polkurier order status check deferred: the API host is rate limited.', $this->context($report, $log) + $context);

            return $report;
        }
        $this->logger->warning('Polkurier order status refresh failed.', $this->context($report, $log) + $context + [
            'failures' => $record->status->failures + 1,
            'next_check_at' => $nextCheckAt?->format(\DATE_ATOM),
        ]);

        return $report;
    }

    /**
     * @param LogContext $log
     */
    private function attempt(
        ShipmentRecord $record,
        AttemptResult $result,
        string $host,
        ?string $accountKey,
        ?AttemptFailure $failure,
        bool $simulated,
        ?int $adminUserId,
        \DateTimeImmutable $startedAt,
        \DateTimeImmutable $finishedAt,
        array $log,
    ): StatusRefreshAttempt {
        return new StatusRefreshAttempt($result, $record->environment, $host, $accountKey, $log['correlation_id'], $failure, $simulated, $adminUserId, $startedAt, $finishedAt);
    }

    /**
     * Runs the store write once; returns the Conflict refusal when the row changed meanwhile, null when written.
     *
     * @param LogContext      $log
     * @param \Closure(): void $write
     */
    private function write(ShipmentRecord $record, StatusRefreshAttempt $attempt, array $log, \Closure $write): ?StatusRefreshReport
    {
        try {
            $write();
        } catch (SubmissionConflictException) {
            return $this->refused(StatusRefreshRefusal::Conflict, $log, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier order status refresh could not be recorded.', [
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
     * The audit row to store with the result: the manual refresh's attempt, none for an automatic check (ADR-0016 Q6).
     *
     * @param LogContext $log
     */
    private static function audit(StatusRefreshAttempt $attempt, array $log): ?StatusRefreshAttempt
    {
        return self::TRIGGER_AUTOMATIC === $log['trigger'] ? null : $attempt;
    }

    /** The base of the order's age for StatusPollingPolicy: when it became `created`. */
    private static function createdAt(ShipmentRecord $record): \DateTimeImmutable
    {
        return $record->resolvedAt ?? $record->submittedAt;
    }

    /**
     * @param LogContext $log
     */
    private function refused(StatusRefreshRefusal $refusal, array $log, ?ShipmentRecord $record = null): StatusRefreshReport
    {
        $report = StatusRefreshReport::refused($refusal, $log['correlation_id'], $record?->environment, $log['host']);
        $this->logger->info('Polkurier order status refresh refused.', $this->context($report, $log));

        return $report;
    }

    /**
     * @param LogContext $log
     *
     * @return array<string, scalar|null>
     */
    private function context(StatusRefreshReport $report, array $log): array
    {
        return $log + [
            'outcome' => $report->outcome->value,
            'refusal' => $report->refusal?->value,
            'failure' => $report->failure?->value,
            'simulated' => $report->simulated,
            'order_number' => $report->orderNumber,
            'status_code' => $report->code,
            'changed' => $report->changed,
        ];
    }
}
