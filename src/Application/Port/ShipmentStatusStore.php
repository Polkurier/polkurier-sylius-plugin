<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Status\DueStatusCheck;
use Polkurier\SyliusPlugin\Application\Status\StatusCheckFailure;
use Polkurier\SyliusPlugin\Application\Status\StatusObservation;
use Polkurier\SyliusPlugin\Application\Status\StatusRefreshAttempt;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Persistence of the status snapshot of a created Polkurier order (R8, ADR-0016).
 *
 * Writes only the status columns of the `created` row of one order (its external_order_id: the slot or a detached
 * order, ADR-0024), and never the
 * row's version: an admin's cancellation that loaded the row before a status write must not see a conflict. The
 * snapshot is read back through ShipmentSubmissionStore::find() or lookupOrder() as ShipmentRecord::$status. A manual refresh also
 * passes its audit row (`status_sync`, ADR-0016 Q6), written in the same transaction as the snapshot.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentStatusStore
{
    /**
     * Created orders whose automatic check is due at $now, the most overdue first, with the channel of their Sylius order.
     * Detached orders (ADR-0024) are listed as well, so one shipment may appear once per live order.
     *
     * A run fetches again without the (channel, environment) profiles it stopped (rejected credentials, a host that
     * answered 429), so their orders do not take the slots of healthy channels. Excluded rows are left out before the
     * limit applies, so they do not use it up.
     *
     * @param \DateTimeImmutable  $now         the run's time
     * @param bool                $simulated   true for orders of the mock transport, false for real ones; a run never mixes them
     * @param int                 $limit       at most this many orders
     * @param string|null         $channelCode only orders of this Sylius channel; null for every channel
     * @param ApiEnvironment|null $environment only orders created in this environment; null for both
     * @param list<array{string, ApiEnvironment}> $exceptProfiles channel code and environment pairs whose orders are left out
     *
     * @return list<DueStatusCheck>
     */
    public function dueForStatusSync(\DateTimeImmutable $now, bool $simulated, int $limit, ?string $channelCode = null, ?ApiEnvironment $environment = null, array $exceptProfiles = []): array;

    /**
     * Stores a successful reading: code, dates, the time of the reading, the time the code changed (only when it
     * did), the next automatic check, and clears the failure count. The observation's waybills, tracking URL and
     * shipment code fill only the row's fields that are empty (no waybill, no URL, no code); stored values are never
     * replaced (R8 S4). Callers pass the observation through StatusObservation::forStoredWaybill() first, so a URL or
     * code of a parcel other than the stored waybill's never reaches the row.
     *
     * @param \DateTimeImmutable|null   $nextCheckAt next automatic check (StatusPollingPolicy); null stops them
     * @param StatusRefreshAttempt|null $audit       the manual refresh to record with it; null for an automatic check
     *
     * @throws SubmissionConflictException when the shipment has no `created` row with that order (or the
     *                                     admin user vanished); nothing is written then
     */
    public function recordStatus(int $shipmentId, string $externalOrderId, StatusObservation $observation, ?\DateTimeImmutable $nextCheckAt, ?StatusRefreshAttempt $audit = null): void;

    /**
     * Stores a failed check: one more failure in a row, its category and the next automatic check. The stored status
     * and the time of the last successful reading stay as they are.
     *
     * @param \DateTimeImmutable|null   $nextCheckAt next automatic check (StatusPollingPolicy); null gives up
     * @param StatusRefreshAttempt|null $audit       the manual refresh to record with it; null for an automatic check
     *
     * @throws SubmissionConflictException when the shipment has no `created` row with that order (or the
     *                                     admin user vanished); nothing is written then
     */
    public function recordStatusFailure(int $shipmentId, string $externalOrderId, StatusCheckFailure $failure, ?\DateTimeImmutable $nextCheckAt, ?StatusRefreshAttempt $audit = null): void;
}
