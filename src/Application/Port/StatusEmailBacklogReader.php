<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\StatusEmailBacklog;

/**
 * Measures the queue and the recent losses of the customer status e-mails (audit PROD-18, ADR-0027).
 *
 * A single failed e-mail does not change the exit code of the cron, so without this read it shows in the logs and on the
 * page of its shipment only. Kept apart from StatusEmailStore, so an own implementation of that port keeps working. Reads
 * only; the production implementation is DoctrineStatusEmailStore, the diagnostic check StatusEmailBacklogCheck reads it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface StatusEmailBacklogReader
{
    /**
     * Counts the e-mails that StatusEmailStore::due() would list at $now, across every channel and without a limit, and
     * those of the send log that will not be sent any more.
     *
     * @param \DateTimeImmutable $now                 the moment the queue is measured at
     * @param int                $overdueAfterSeconds an e-mail whose status change (or, for an unsettled one, first reservation)
     *                                                is strictly more than this many seconds before $now counts as overdue (unsettled)
     * @param int                $recentSeconds       given up e-mails count when their last attempt ended at most this many seconds before $now
     *
     * @return StatusEmailBacklog the counters and the oldest status change that waits for its e-mail
     */
    public function measure(\DateTimeImmutable $now, int $overdueAfterSeconds, int $recentSeconds): StatusEmailBacklog;
}
