<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * How the customer status e-mails keep up, as StatusEmailBacklogReader measured it (ADR-0027).
 *
 * Read model for the `status_email.backlog` diagnostic check. Covers every channel with a status list; counters and one
 * date only, never an address or an order number.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final readonly class StatusEmailBacklog
{
    /**
     * @param int                     $due            e-mails the cron would send now, ignoring its batch limit
     * @param int                     $overdue        of those, the ones whose status changed longer ago than the threshold
     * @param \DateTimeImmutable|null $oldestChangeAt the earliest status change among the due e-mails; null when none is due
     * @param int                     $givenUp        e-mails whose last allowed attempt failed recently; they are never sent
     * @param int                     $unsettled      e-mails reserved longer ago than the threshold without a recorded outcome:
     *                                                the process ended while sending, so they are not sent again
     */
    public function __construct(
        public int $due,
        public int $overdue,
        public ?\DateTimeImmutable $oldestChangeAt,
        public int $givenUp,
        public int $unsettled,
    ) {
    }
}
