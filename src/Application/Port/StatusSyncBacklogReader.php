<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Status\StatusSyncBacklog;

/**
 * Measures the queue of the automatic status checks (PERF-10).
 *
 * A cron run checks at most status_sync.batch_limit due orders, so when the queue grows faster than the runs drain it
 * nothing in the run's report shows it. This read counts the orders ShipmentStatusStore::dueForStatusSync() would list
 * without the limit and how long the oldest of them has waited. Reads only; the production implementation is
 * DoctrineShipmentStatusStore behind the DoctrineShipmentSubmissionStore facade, the diagnostic check
 * StatusSyncBacklogCheck reads it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface StatusSyncBacklogReader
{
    /**
     * Counts the orders due for an automatic status check at $now, across every channel and environment.
     *
     * Uses exactly the filters of ShipmentStatusStore::dueForStatusSync() (`created` rows of one transport, detached orders included, whose
     * next check is not after $now) but no batch limit, so the counts show whether the cron keeps up.
     *
     * @param \DateTimeImmutable $now                 the moment the queue is measured at
     * @param bool               $simulated           true for orders of the mock transport, false for real ones
     * @param int                $overdueAfterSeconds an order whose next check is strictly more than this many seconds before $now counts as overdue
     *
     * @return StatusSyncBacklog the number of due and overdue orders and the oldest next-check time
     */
    public function measure(\DateTimeImmutable $now, bool $simulated, int $overdueAfterSeconds): StatusSyncBacklog;
}
