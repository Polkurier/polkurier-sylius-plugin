<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

/**
 * The rule that tells which waybills in a Sylius tracking code are stale: those of cancelled orders of the same shipment
 * (ADR-0013, annex 2026-12-15 J1, J7, J13).
 *
 * Shared by SyncShipmentTracking (which replaces such a value with the live waybill) and the admin page of the order
 * (which shows the `stale` state and the replace button), so the page and the write never disagree. Only the default
 * waybill of a cancelled, non-simulated order counts; the history read is bounded by HISTORY_LIMIT. Pure function.
 * It reads only the two fields it needs from the orders that ShipmentCancellationStore::cancelledOrdersOf() returns,
 * so the Tracking module does not depend on the Cancellation module, which already depends on it (audit QUAL-01).
 *
 * @internal
 */
final class StaleWaybills
{
    /** How many cancelled orders of a shipment, newest first, are read as candidates (J13). */
    public const HISTORY_LIMIT = 20;

    private function __construct()
    {
    }

    /**
     * Default waybills of the given cancelled orders that may be replaced by the live waybill.
     *
     * @param iterable<object{waybills: list<string>, simulated: bool}> $cancelled   cancelled orders of one shipment
     * @param string               $liveWaybill default waybill of the live order; never returned as stale
     *
     * @return list<string> distinct waybills, in the order of $cancelled
     */
    public static function among(iterable $cancelled, string $liveWaybill): array
    {
        $stale = [];
        foreach ($cancelled as $order) {
            $waybill = $order->waybills[0] ?? '';
            if (!$order->simulated && '' !== $waybill && $waybill !== $liveWaybill && !\in_array($waybill, $stale, true)) {
                $stale[] = $waybill;
            }
        }

        return $stale;
    }
}
