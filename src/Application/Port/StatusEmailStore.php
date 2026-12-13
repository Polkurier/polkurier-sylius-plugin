<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\StatusEmail\DueStatusEmail;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailRecord;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailState;

/**
 * Port of the customer status e-mail log and of the "which e-mails are due" query (ADR-0027).
 *
 * Application layer. The Doctrine adapter reads `polkurier_shipment`, the Sylius order and channel and the channel's
 * shipping defaults in one query and keeps the log in `polkurier_status_email`; an in-memory twin backs the unit tests and
 * shares the contract tests. The log is keyed by the pair (external order id, status code), which a unique index enforces:
 * that index, not the run lock, is what makes an e-mail go out at most once (invariant 2).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface StatusEmailStore
{
    /**
     * The e-mails due now, oldest status change first.
     *
     * Due means: a Polkurier order in state `created`, not simulated, submitted or resolved within
     * StatusEmailPolicy::MAX_ORDER_AGE_DAYS; its current status is one of PolkurierOrderStatus::customerEmailStatuses() and
     * on the status list of the order's channel; the status changed at or after StatusEmailPolicy::changedSince() for that
     * channel; the log has no entry for the pair other than Failed with fewer than StatusEmailPolicy::MAX_ATTEMPTS
     * attempts, and no Sent or Sending entry for a status that ends the e-mails (PolkurierOrderStatus::endsCustomerEmails()).
     *
     * @param \DateTimeImmutable $now         current time
     * @param int                $limit       most entries to return, at least 1
     * @param string|null        $channelCode only orders of this channel; null = every channel
     *
     * @return list<DueStatusEmail>
     *
     * @throws \Throwable when the database cannot be read
     */
    public function due(\DateTimeImmutable $now, int $limit, ?string $channelCode = null): array;

    /**
     * How many e-mails are due now, by the rule of due(), for --dry-run.
     *
     * @param \DateTimeImmutable $now         current time
     * @param string|null        $channelCode only orders of this channel; null = every channel
     *
     * @throws \Throwable when the database cannot be read
     */
    public function countDue(\DateTimeImmutable $now, ?string $channelCode = null): int;

    /**
     * Reserves one due e-mail before it is sent (invariant 10): writes a Sending entry, or turns a Failed entry with
     * attempts left into Sending and counts the attempt. The write succeeds only while the Polkurier order is still
     * `created` with the same status and no other run holds the pair.
     *
     * @param DueStatusEmail     $due           the e-mail to reserve
     * @param string             $correlationId correlation id of the run
     * @param \DateTimeImmutable $now           current time
     *
     * @return bool true when this run may send it; false when the pair is taken or the order changed
     *
     * @throws \Throwable when the database cannot be written
     */
    public function claim(DueStatusEmail $due, string $correlationId, \DateTimeImmutable $now): bool;

    /**
     * Records the outcome of a claimed e-mail.
     *
     * @param DueStatusEmail     $due   the claimed e-mail
     * @param StatusEmailState   $state Sent, Failed or Skipped
     * @param \DateTimeImmutable $now   current time
     *
     * @throws \Throwable when the database cannot be written
     */
    public function settle(DueStatusEmail $due, StatusEmailState $state, \DateTimeImmutable $now): void;

    /**
     * Deletes the log entries created before a cut-off (K15).
     *
     * @param \DateTimeImmutable $before entries created earlier are deleted
     *
     * @return int entries deleted
     *
     * @throws \Throwable when the database cannot be written
     */
    public function prune(\DateTimeImmutable $before): int;

    /**
     * The log entries of some Polkurier orders, for the admin's "customer notified" line (K16). One query for all of them.
     *
     * @param list<string> $externalOrderIds attempt markers of the orders
     *
     * @return array<string, list<StatusEmailRecord>> by external order id, oldest first; orders without entries are absent
     *
     * @throws \Throwable when the database cannot be read
     */
    public function recordsOf(array $externalOrderIds): array;
}
