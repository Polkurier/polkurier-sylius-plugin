<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\OrderList\OrderShipmentState;

/**
 * Read port behind the quick action of the Sylius admin order list (ADR-0026).
 *
 * Exists so one page of the order list (10 to 50 rows) learns the Polkurier state of every shipment of its orders in a
 * single query instead of one lookup per row (invariant 2). Implementations read the database only, never the API
 * (invariant 1), select no recipient data and no frozen request (invariant 3), and resolve the shipping method mapping
 * in the order's own channel, so a mapping of another channel never applies (invariant 4).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface OrderShipmentStatesReader
{
    /**
     * The Sylius shipments of the given orders with their Polkurier state.
     *
     * Ids that are not orders, and orders without shipments, are absent from the result. Only the active
     * `polkurier_shipment` row of a shipment (`active_marker = 1`) gives its state; inactive rows are counted only as
     * live detached orders (ADR-0024: not `cancelled`). An empty id list runs no query.
     *
     * @param list<int> $orderIds ids of Sylius orders, at most a few hundred (one grid page)
     *
     * @return array<int, list<OrderShipmentState>> Sylius order id => its shipments, by ascending shipment id
     */
    public function forOrders(array $orderIds): array;
}
