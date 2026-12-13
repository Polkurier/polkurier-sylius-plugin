<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;

/**
 * Read port for the shipment tracking block of the shop account order page (ADR-0025, variant A).
 *
 * Exists so the shop never reads the admin model of a shipment (frozen request, prices, Polkurier order number):
 * implementations select only the whitelisted columns of CustomerOrderTracking. They answer the whole order in one
 * query (invariant 2), resolve the channel from the order itself (invariant 4) and never call the Polkurier API
 * (invariant 1). They do not check who owns the order: callers may use it only on pages Sylius has already authorized
 * for the customer (invariant 6).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface CustomerTrackingReader
{
    /**
     * Live Polkurier orders of every shipment of a Sylius order, for the customer.
     *
     * Live means `created`, `cancelling` or `cancel_unknown`, on the active row or on a detached one (ADR-0024); drafts,
     * unresolved submissions, cancelled history rows and simulated orders are never returned (K5, K6). The result is
     * empty when the order's channel has customer tracking off or no shipping defaults (K2).
     *
     * @param int $orderId id of the Sylius order
     *
     * @return array<int, list<CustomerOrderTracking>> Sylius shipment id => its live orders, oldest first; shipments
     *                                                 without a live order are absent
     */
    public function liveOrdersOfOrder(int $orderId): array;
}
