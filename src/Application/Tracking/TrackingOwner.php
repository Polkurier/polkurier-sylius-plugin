<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;

/**
 * The rule that picks which Polkurier order of a Sylius shipment owns its tracking code (ADR-0024 H10).
 *
 * Shared by SyncShipmentTracking (which writes the number after an order is created) and ResolveTrackingWaybill
 * (which fills an empty tracking code at the Sylius `ship` transition, R6c), so both answer the question the same way:
 * the oldest live order that is not simulated and has a default waybill holds the field. Pure function, no I/O.
 *
 * @internal
 */
final class TrackingOwner
{
    private function __construct()
    {
    }

    /**
     * Picks the order whose default waybill belongs in the Sylius tracking code.
     *
     * @param list<ShipmentRecord> $oldestFirst live orders of one shipment, oldest first: the detached orders, then the slot
     *
     * @return ShipmentRecord|null the first non-simulated order with a waybill, or null when none qualifies
     */
    public static function among(array $oldestFirst): ?ShipmentRecord
    {
        foreach ($oldestFirst as $order) {
            if (!$order->simulated && '' !== ($order->waybills[0] ?? '')) {
                return $order;
            }
        }

        return null;
    }
}
