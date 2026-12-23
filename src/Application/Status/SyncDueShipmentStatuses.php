<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\ShipmentStatusStore;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * One pass of the automatic status checks of created Polkurier orders (R8 S5, ADR-0016 Q3, Q4 and Q13).
 *
 * Application-layer use case behind the console command `polkurier:shipments:sync-statuses`, which a cron runs every
 * few minutes; how often one order is looked at is decided by its `status_next_check_at` (StatusPollingPolicy), not by
 * the cron. One run at a time (a non-blocking lock in the shared lock store); it lists at most a batch of due orders of
 * its transport (ShipmentStatusStore), most overdue first, and hands each to the DueStatusChecker
 * (RefreshShipmentStatus) with a gate that the check asks right before calling the API. The gate keeps a steady pace
 * (requests_per_minute, well below the per-host budget, so the admin and the checkout always keep the rest of it) and
 * refuses hosts this run has stopped:
 *  - a rate limit (429 from the service, or the local guard refusing) stops the host for the rest of the run;
 *  - MAX_HOST_FAILURES transport or 5xx failures in a row stop the host;
 *  - an authentication failure stops the channel's profile of that environment.
 * A profile ("channel/environment") whose check stopped a host or its own credentials, or whose order the gate refused
 * because of a stopped host, is set aside for the rest of the run: its further orders are skipped without being
 * handed to the checker. Such stop-skipped orders stay due (nothing is written), so they would head every run's list
 * and starve the healthy channels; their slots are therefore freed. After a list is walked with freed slots, the run
 * lists that many more due orders as of the same time, leaving the set-aside profiles out (and dropping orders an
 * earlier list already returned), until no slot is freed or nothing new comes. Every other order uses a slot, so the
 * checks of one run never exceed its limit; the reported `due` counts the unique orders of all lists and may exceed it.
 * Only authentication failures are reported as stopped profiles; profiles set aside because of a host stay internal.
 * The run also ends at its time limit. On the mock transport only simulated orders are handled and nothing is paced.
 * One shipment can have several due orders (its slot and detached ones, ADR-0024); each is listed, checked and counted
 * on its own. A check that brought the first waybill of an order is followed by SyncShipmentTracking, after the check
 * released the shipment's lock (ADR-0016 Tracking), for the order that was checked (ADR-0024 H10). Logs (channel `polkurier`) carry counters, channel codes, environments and hosts.
 * Every run that took the lock is also stored as one row (StatusSyncRunStore, R8 S6), so the admin sees when the cron
 * last ran; a failure to store that row is logged and does not change the run's result.
 *
 * @internal
 */
final class SyncDueShipmentStatuses
{
    /** Name of the lock that keeps runs from overlapping, in the shared lock store. */
    public const LOCK_NAME = 'polkurier_status_sync_run';

    /** The run lock outlives the time limit by this much, to cover the last call (bounded by the SDK timeouts). */
    public const LOCK_MARGIN_SECONDS = 300;

    /** Transport or 5xx failures in a row after which a host is left alone for the rest of the run. */
    public const MAX_HOST_FAILURES = 5;

    /**
     * @param bool $simulated         whether the transport is `mock`: the run handles simulated orders only, without pacing
     * @param bool $enabled           `status_sync.enabled`; a disabled run does nothing
     * @param int  $requestsPerMinute pace of the API calls of one run
     * @param int  $batchLimit        default number of due orders one run lists
     * @param int  $timeLimitSeconds  default time limit of one run
     * @param StatusSyncRunStore|null $runs where finished runs are recorded; null records nothing
     */
    public function __construct(
        private readonly ShipmentStatusStore $statuses,
        private readonly DueStatusChecker $checker,
        private readonly SyncShipmentTracking $tracking,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly bool $enabled,
        private readonly int $requestsPerMinute,
        private readonly int $batchLimit,
        private readonly int $timeLimitSeconds,
        private readonly ?StatusSyncRunStore $runs = null,
    ) {
    }

    /**
     * Checks the due orders once, within the limits, and reports what happened.
     *
     * An unreadable list of due orders (also in a dry run), a failure to store a result (after the use case logged it) or
     * an unavailable lock store ends the run as StoreFailure; the counters of the work done until then stay in the report.
     *
     * @param int|null            $limit            at most this many due orders; null for the configured batch limit
     * @param int|null            $timeLimitSeconds stop after this many seconds; null for the configured time limit
     * @param bool                $dryRun           only count the due orders per channel and environment; no lock, no call, no write
     * @param string|null         $channelCode      only orders of this Sylius channel
     * @param ApiEnvironment|null $environment      only orders created in this environment
     *
     * @return StatusSyncRunReport why the run ended and its counters
     */
    public function __invoke(?int $limit = null, ?int $timeLimitSeconds = null, bool $dryRun = false, ?string $channelCode = null, ?ApiEnvironment $environment = null): StatusSyncRunReport
    {
        $correlationId = CorrelationId::generate();
        if (!$this->enabled) {
            return new StatusSyncRunReport(StatusSyncStop::Disabled, $correlationId, $this->simulated);
        }

        $limit ??= $this->batchLimit;
        $timeLimitSeconds ??= $this->timeLimitSeconds;
        if ($dryRun) {
            try {
                $due = $this->statuses->dueForStatusSync($this->clock->now(), $this->simulated, $limit, $channelCode, $environment);
            } catch (\Throwable $exception) {
                $this->logUnreadableList($exception, $correlationId);

                return new StatusSyncRunReport(StatusSyncStop::StoreFailure, $correlationId, $this->simulated);
            }

            return new StatusSyncRunReport(StatusSyncStop::DryRun, $correlationId, $this->simulated, \count($due), dueByProfile: self::byProfile($due));
        }

        $lock = $this->lockFactory->createLock(self::LOCK_NAME, $timeLimitSeconds + self::LOCK_MARGIN_SECONDS, autoRelease: false);

        try {
            if (!$lock->acquire(false)) {
                $this->logger->info('Polkurier status sync run skipped: another run is in progress.', ['correlation_id' => $correlationId]);

                return new StatusSyncRunReport(StatusSyncStop::AlreadyRunning, $correlationId, $this->simulated);
            }
        } catch (\Throwable $exception) {
            $this->logger->critical('Polkurier status sync run stopped: the lock store is unavailable.', [
                'correlation_id' => $correlationId,
                'exception_class' => get_debug_type($exception),
            ]);

            return new StatusSyncRunReport(StatusSyncStop::StoreFailure, $correlationId, $this->simulated);
        }

        try {
            return $this->run($correlationId, $limit, $timeLimitSeconds, $channelCode, $environment);
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId);
        }
    }

    private function run(string $correlationId, int $limit, int $timeLimitSeconds, ?string $channelCode, ?ApiEnvironment $environment): StatusSyncRunReport
    {
        $startedAt = $this->clock->now();
        $state = new StatusSyncRunState($this->now() + $timeLimitSeconds);
        $due = $this->listDue($state, $correlationId, $startedAt, $limit, $channelCode, $environment);
        if (null !== $due) {
            $this->logger->info('Polkurier status sync run started.', [
                'correlation_id' => $correlationId,
                'simulated' => $this->simulated,
                'due' => \count($due),
                'limit' => $limit,
                'time_limit' => $timeLimitSeconds,
            ]);
        }

        $stop = StatusSyncStop::StoreFailure;
        $listed = $due ?? [];
        while (null !== $due) {
            $stop = $this->walk($state, $due, $correlationId);
            if (StatusSyncStop::Completed !== $stop || 0 === $state->freedSlots || $this->now() >= $state->deadline) {
                break;
            }
            // Orders skipped because of a stop gave their slots away: list that many more, without the profiles set
            // aside, as of the same time, so a stopped account never starves the others.
            $freed = $state->freedSlots;
            $due = $this->listDue($state, $correlationId, $startedAt, $freed, $channelCode, $environment, array_values($state->setAsideProfiles));
            if (null === $due) {
                $stop = StatusSyncStop::StoreFailure;

                break;
            }
            if ([] === $due) {
                break;
            }
            $listed = [...$listed, ...$due];
            $this->logger->info('Polkurier status sync run listed more due orders.', [
                'correlation_id' => $correlationId,
                'due' => \count($due),
                'limit' => $freed,
            ]);
        }

        $report = new StatusSyncRunReport(
            $stop,
            $correlationId,
            $this->simulated,
            \count($listed),
            $state->checked,
            $state->changed,
            $state->waybillsFilled,
            $state->failed,
            $state->skipped,
            self::byProfile($listed),
            $state->stoppedHosts,
            array_keys($state->stoppedProfiles),
        );
        $this->logger->info('Polkurier status sync run finished.', [
            'correlation_id' => $correlationId,
            'simulated' => $this->simulated,
            'stop' => $stop->value,
            'due' => $report->due,
            'checked' => $report->checked,
            'changed' => $report->changed,
            'waybills_filled' => $report->waybillsFilled,
            'failed' => $report->failed,
            'skipped' => $report->skipped,
            'not_reached' => $report->notReached(),
            'stopped_hosts' => implode(',', array_keys($report->stoppedHosts)),
            'stopped_profiles' => implode(',', $report->stoppedProfiles),
        ]);
        $this->recordRun($report, $startedAt);

        return $report;
    }

    /**
     * Lists due orders and keeps only those no earlier list of this run returned (a busy order or one deferred by a
     * rate limit stays due and may come back), so no order is handed or counted twice.
     *
     * @param list<array{string, ApiEnvironment}> $exceptProfiles
     *
     * @return list<DueStatusCheck>|null null when the store could not be read (logged)
     */
    private function listDue(StatusSyncRunState $state, string $correlationId, \DateTimeImmutable $now, int $limit, ?string $channelCode, ?ApiEnvironment $environment, array $exceptProfiles = []): ?array
    {
        try {
            $due = $this->statuses->dueForStatusSync($now, $this->simulated, $limit, $channelCode, $environment, $exceptProfiles);
        } catch (\Throwable $exception) {
            $this->logUnreadableList($exception, $correlationId);

            return null;
        }

        $new = [];
        foreach ($due as $check) {
            if (!isset($state->seen[$check->externalOrderId])) {
                $state->seen[$check->externalOrderId] = true;
                $new[] = $check;
            }
        }

        return $new;
    }

    /** Logs a failed read of the due orders by its class only: the message may hold SQL values. */
    private function logUnreadableList(\Throwable $exception, string $correlationId): void
    {
        $this->logger->critical('Polkurier status sync run stopped: the due orders could not be read.', [
            'correlation_id' => $correlationId,
            'exception_class' => get_debug_type($exception),
        ]);
    }

    /**
     * Hands one list to the checker and counts the results; orders of a profile set aside are skipped and free their slot.
     *
     * @param list<DueStatusCheck> $due
     *
     * @return StatusSyncStop Completed when the whole list was walked, otherwise why the walk ended
     */
    private function walk(StatusSyncRunState $state, array $due, string $correlationId): StatusSyncStop
    {
        $state->freedSlots = 0;
        foreach ($due as $check) {
            if ($this->now() >= $state->deadline) {
                return StatusSyncStop::TimeLimit;
            }
            if (isset($state->setAsideProfiles[self::profileOf($check)])) {
                ++$state->skipped;
                ++$state->freedSlots;

                continue;
            }

            try {
                $report = $this->checker->checkDue($check, fn (string $host): bool => $this->mayCall($state, $host));
            } catch (\Throwable $exception) {
                // The use case already logged the failed write with its ids; the database needs attention, so stop.
                $this->logger->critical('Polkurier status sync run stopped: a result could not be stored.', [
                    'correlation_id' => $correlationId,
                    'shipment_id' => $check->shipmentId,
                    'exception_class' => get_debug_type($exception),
                ]);
                ++$state->failed;

                return StatusSyncStop::StoreFailure;
            }

            $this->count($state, $report, $check, $correlationId);
            if (StatusRefreshOutcome::Refreshed === $report->outcome && $report->waybillFilled) {
                // The check released the shipment's lock; the tracking sync takes it again and never throws.
                ($this->tracking)($check->shipmentId, $check->externalOrderId);
            }
            if ($state->outOfTime) {
                return StatusSyncStop::TimeLimit;
            }
        }

        return StatusSyncStop::Completed;
    }

    /** Stores the run's row; a failure is logged (the run's own result stands) and never thrown. */
    private function recordRun(StatusSyncRunReport $report, \DateTimeImmutable $startedAt): void
    {
        if (null === $this->runs) {
            return;
        }

        try {
            $this->runs->record($report, $startedAt, $this->clock->now());
        } catch (\Throwable $exception) {
            $this->logger->error('Polkurier status sync run could not be recorded.', [
                'correlation_id' => $report->correlationId,
                'exception_class' => get_debug_type($exception),
            ]);
        }
    }

    /**
     * The gate the check asks right before calling the API: refuses a stopped host, otherwise waits for the next
     * request slot (real transport only) unless that would pass the deadline.
     */
    private function mayCall(StatusSyncRunState $state, string $host): bool
    {
        if (isset($state->stoppedHosts[$host])) {
            return false;
        }

        if (!$this->simulated && null !== $state->lastCallAt) {
            $wait = $state->lastCallAt + 60 / $this->requestsPerMinute - $this->now();
            if ($wait > 0) {
                if ($this->now() + $wait >= $state->deadline) {
                    $state->outOfTime = true;

                    return false;
                }
                $this->clock->sleep($wait);
            }
        }
        $state->lastCallAt = $this->now();

        return true;
    }

    /** Adds one check to the counters and applies the stop rules. */
    private function count(StatusSyncRunState $state, StatusRefreshReport $report, DueStatusCheck $check, string $correlationId): void
    {
        $host = $report->host;
        switch ($report->outcome) {
            case StatusRefreshOutcome::Refreshed:
                ++$state->checked;
                $state->changed += (int) $report->changed;
                $state->waybillsFilled += (int) $report->waybillFilled;
                $this->hostAnswered($state, $host);

                return;
            case StatusRefreshOutcome::Refused:
                ++$state->skipped;
                if (StatusRefreshRefusal::Stopped === $report->refusal && !$state->outOfTime && null !== $host && isset($state->stoppedHosts[$host])) {
                    // The profile is served by a host this run stopped: its other orders would only be refused too.
                    ++$state->freedSlots;
                    $this->setAside($state, $check);
                }

                return;
            case StatusRefreshOutcome::NotFound:
            case StatusRefreshOutcome::OrderMismatch:
                ++$state->failed;
                $this->hostAnswered($state, $host);

                return;
            case StatusRefreshOutcome::Failed:
                ++$state->failed;

                break;
        }

        match ($report->failure) {
            StatusCheckFailure::RateLimited => $this->stopHost($state, $check, $host, StatusCheckFailure::RateLimited, $correlationId),
            StatusCheckFailure::Authentication => $this->stopProfile($state, $check, $correlationId),
            StatusCheckFailure::Transport, StatusCheckFailure::Unavailable => $this->hostFailed($state, $check, $host, $report->failure, $correlationId),
            StatusCheckFailure::Validation, StatusCheckFailure::Business => $this->hostAnswered($state, $host),
            default => null, // no call was made (profile mismatch, configuration) or nothing is known about the host
        };
    }

    private function hostAnswered(StatusSyncRunState $state, ?string $host): void
    {
        if (null !== $host) {
            $state->hostFailures[$host] = 0;
        }
    }

    private function hostFailed(StatusSyncRunState $state, DueStatusCheck $check, ?string $host, StatusCheckFailure $failure, string $correlationId): void
    {
        if (null === $host) {
            return;
        }
        $state->hostFailures[$host] = ($state->hostFailures[$host] ?? 0) + 1;
        if ($state->hostFailures[$host] >= self::MAX_HOST_FAILURES) {
            $this->stopHost($state, $check, $host, $failure, $correlationId);
        }
    }

    /** Stops the host for the rest of the run and sets aside the profile whose check stopped it. */
    private function stopHost(StatusSyncRunState $state, DueStatusCheck $check, ?string $host, StatusCheckFailure $failure, string $correlationId): void
    {
        if (null === $host) {
            return;
        }
        $this->setAside($state, $check);
        if (isset($state->stoppedHosts[$host])) {
            return;
        }
        $state->stoppedHosts[$host] = $failure->value;
        $this->logger->warning('Polkurier status sync run stopped calling an API host.', [
            'correlation_id' => $correlationId,
            'host' => $host,
            'failure' => $failure->value,
        ]);
    }

    private function stopProfile(StatusSyncRunState $state, DueStatusCheck $check, string $correlationId): void
    {
        $profile = self::profileOf($check);
        if (isset($state->stoppedProfiles[$profile])) {
            return;
        }
        $state->stoppedProfiles[$profile] = true;
        $this->setAside($state, $check);
        $this->logger->warning('Polkurier status sync run stopped checking a channel profile: authentication failed.', [
            'correlation_id' => $correlationId,
            'profile' => $profile,
        ]);
    }

    /** Leaves the check's profile out of the rest of the run: its orders are skipped and no longer listed. */
    private function setAside(StatusSyncRunState $state, DueStatusCheck $check): void
    {
        $state->setAsideProfiles[self::profileOf($check)] ??= [$check->channelCode, $check->environment];
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private static function profileOf(DueStatusCheck $check): string
    {
        return $check->channelCode . '/' . $check->environment->value;
    }

    /**
     * @param list<DueStatusCheck> $due
     *
     * @return array<string, int>
     */
    private static function byProfile(array $due): array
    {
        $counts = [];
        foreach ($due as $check) {
            $profile = self::profileOf($check);
            $counts[$profile] = ($counts[$profile] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
