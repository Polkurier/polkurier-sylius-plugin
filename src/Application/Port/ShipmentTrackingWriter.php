<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingWrite;

/**
 * Writes the Polkurier waybill into the tracking code of a Sylius shipment (R6 S4, ADR-0013 D2, F2–F6).
 *
 * The only place the plugin touches `sylius_shipment.tracking`. One atomic conditional write: the
 * value is set only when the field is empty (NULL or whitespace) and the shipment is `ready` or
 * `shipped`; the shipment state, the order and every amount stay untouched. The adapter never reads
 * or logs the existing tracking text beyond comparing it with the waybill. The only exception to "never
 * replace another value" is replaceIfStale(): the waybill of a cancelled order of the same shipment
 * (ADR-0013, annex 2026-12-15 J1–J4).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentTrackingWriter
{
    /**
     * Sets the tracking code of the Sylius shipment to the waybill when the field is empty.
     *
     * @param int                $shipmentId id of the Sylius shipment
     * @param string             $waybill    the default waybill of the Polkurier order (TOKEN_PATTERN, ≤ 64 chars)
     * @param \DateTimeImmutable $now        moment of the write (the shipment's `updated_at`)
     *
     * @return TrackingWrite Written when set now; AlreadySet when the field already holds this waybill;
     *                       KeptOther when it holds another value (left as is); NotEligible when the
     *                       shipment does not exist or is neither `ready` nor `shipped`
     */
    public function writeIfEmpty(int $shipmentId, string $waybill, \DateTimeImmutable $now): TrackingWrite;

    /**
     * Empties the tracking code of the Sylius shipment when it holds exactly the waybill of a cancelled order.
     *
     * One atomic conditional write (`tracking = :waybill AND state <> 'shipped'`); the shipment state, the order
     * and every amount stay untouched.
     *
     * @param int                $shipmentId id of the Sylius shipment
     * @param string             $waybill    the default waybill of the cancelled Polkurier order
     * @param \DateTimeImmutable $now        moment of the write (the shipment's `updated_at`)
     *
     * @return TrackingClear Cleared when emptied now; NotOurs when the field is empty or holds another value;
     *                       Shipped when it holds the waybill but the shipment is `shipped`; NotEligible when the
     *                       shipment does not exist
     */
    public function clearIfMatches(int $shipmentId, string $waybill, \DateTimeImmutable $now): TrackingClear;

    /**
     * Replaces the tracking code of the Sylius shipment with the waybill when it holds one of the given stale waybills.
     *
     * Exists because a shipment marked as shipped keeps the waybill of its cancelled order (F14) and Sylius offers no
     * field to correct it; the caller passes only waybills of cancelled, non-simulated orders of this very shipment, so
     * a value typed by a person is never replaced (ADR-0013, annex 2026-12-15 J1, J4). One atomic conditional write
     * (`state IN ('ready','shipped') AND tracking IN (:stale)`); the shipment state, the order and every amount stay
     * untouched. An empty list returns false without touching the storage.
     *
     * @param int                $shipmentId    id of the Sylius shipment
     * @param list<string>       $staleWaybills default waybills of cancelled orders of this shipment
     * @param string             $waybill       the default waybill of the live Polkurier order (TOKEN_PATTERN, ≤ 64 chars)
     * @param \DateTimeImmutable $now           moment of the write (the shipment's `updated_at`)
     *
     * @return bool true when the field held one of the stale waybills and now holds $waybill; false otherwise
     *              (another value, empty field, missing shipment or a state other than `ready` and `shipped`)
     */
    public function replaceIfStale(int $shipmentId, array $staleWaybills, string $waybill, \DateTimeImmutable $now): bool;
}
