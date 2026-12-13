<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Psr\Clock\ClockInterface;

/**
 * Checks that the automatic status sync keeps up with its queue (PERF-10).
 *
 * StatusSyncCheck only proves the cron runs; a run lists at most status_sync.batch_limit due orders, so a queue that
 * outgrows the runs stays unnoticed. This check reads the backlog (StatusSyncBacklogReader) and warns when orders have
 * waited longer than StatusSyncHealthCheck::STALE_AFTER_SECONDS, or when each of the last RECENT_RUNS runs
 * (StatusSyncRunStore) stopped at its time limit with orders left unchecked. Looks at the active transport only and
 * reports counters and one date, never order data. Nothing is reported while the sync is disabled: StatusSyncCheck
 * already warns about that.
 *
 * @internal
 */
final class StatusSyncBacklogCheck implements DiagnosticCheck
{
    public const ID = 'status_sync.backlog';

    /** How many of the newest runs must all have left orders unchecked before the run limits are reported. */
    private const RECENT_RUNS = 3;

    /**
     * @param bool $enabled   whether the automatic status sync is enabled (status_sync.enabled)
     * @param bool $simulated true when the mock transport is active (its orders and runs are kept apart from real ones)
     */
    public function __construct(
        private readonly StatusSyncBacklogReader $backlog,
        private readonly StatusSyncRunStore $runs,
        private readonly ClockInterface $clock,
        private readonly bool $enabled,
        private readonly bool $simulated,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        if (!$this->enabled) {
            return [];
        }

        $backlog = $this->backlog->measure($this->clock->now(), $this->simulated, StatusSyncHealthCheck::STALE_AFTER_SECONDS);
        if ($backlog->overdue > 0) {
            return [new CheckResult(self::ID, CheckStatus::Warning, sprintf(
                '%d orders have waited more than %d hours for their status check (oldest due since %s). The status sync cannot keep up: see "Capacity" in the README (raise status_sync.batch_limit or run the cron more often). If polkurier:shipments:sync-statuses ends with exit code 3, a channel\'s API credentials or a blocked API host hold these orders back instead: see the command\'s warnings.',
                $backlog->overdue,
                StatusSyncHealthCheck::STALE_AFTER_SECONDS / 3600,
                $backlog->oldestDueAt?->format('Y-m-d H:i:s') ?? 'unknown',
            ))];
        }

        $recentRuns = $this->runs->recentRuns(self::RECENT_RUNS, $this->simulated);
        if (self::RECENT_RUNS === \count($recentRuns) && [] === array_filter($recentRuns, static fn ($run): bool => $run->notReached <= 0)) {
            return [new CheckResult(self::ID, CheckStatus::Warning, 'The last 3 status sync runs each left orders unchecked at their time limit; raise status_sync.time_limit or status_sync.requests_per_minute, or run the cron more often.')];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf('%d orders are due for a status check.', $backlog->due))];
    }
}
