<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\OrderList;

/**
 * What the order list needs to know about one Sylius shipment (ADR-0026): the Sylius states, whether its shipping
 * method is mapped in the order's channel, and the active Polkurier row, if any.
 *
 * Read by OrderShipmentStatesReader and turned into an OrderListTarget. Holds no recipient data, no frozen request
 * and no price: only states, ids and the Polkurier order number, which the admin list may show.
 *
 * @internal
 */
final class OrderShipmentState
{
    /**
     * @param int         $orderId            id of the Sylius order
     * @param int         $shipmentId         id of the Sylius shipment (the `{id}` of the plugin's shipment routes)
     * @param string|null $orderState         Sylius order state, e.g. `new`, `fulfilled`, `cancelled`
     * @param string|null $shipmentState      Sylius shipment state, e.g. `ready`, `shipped`, `cancelled`
     * @param bool        $mapped             the shipment's method has a Polkurier service mapped in the order's channel
     * @param string|null $polkurierState     raw `state` of the active `polkurier_shipment` row; null without an active row
     * @param string|null $orderNumber        Polkurier order number of the active row, when known
     * @param bool        $simulated          the active row was created on the mock transport
     * @param int         $detachedLiveOrders live detached orders of the shipment (ADR-0024 additional parcels)
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $shipmentId,
        public readonly ?string $orderState,
        public readonly ?string $shipmentState,
        public readonly bool $mapped,
        public readonly ?string $polkurierState = null,
        public readonly ?string $orderNumber = null,
        public readonly bool $simulated = false,
        public readonly int $detachedLiveOrders = 0,
    ) {
    }
}
