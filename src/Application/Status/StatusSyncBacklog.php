<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * How far the automatic status checks lag behind, as StatusSyncBacklogReader measured it (PERF-10).
 *
 * Read model for the `status_sync.backlog` diagnostic check: a run of polkurier:shipments:sync-statuses lists at most
 * status_sync.batch_limit due orders, so a queue that outgrows one run is invisible in the run's own counters. These
 * numbers count every due order regardless of that limit. Counters and one date only, no order data.
 *
 * @internal
 */
final readonly class StatusSyncBacklog
{
    /**
     * @param int                     $due         orders the cron would list now, ignoring the batch limit
     * @param int                     $overdue     of those, the orders due for longer than the threshold
     * @param \DateTimeImmutable|null $oldestDueAt the earliest next-check time among the due orders; null when none is due
     */
    public function __construct(
        public int $due,
        public int $overdue,
        public ?\DateTimeImmutable $oldestDueAt,
    ) {
    }
}
