<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\CustomerPickupPoint;

/**
 * Reads the pickup points of a placed order for its customer (ADR-0035, R4c).
 *
 * Port behind the shop's account block and e-mail fragment. One read per order, no Polkurier API call: per shipment the
 * points its sent Polkurier orders go to, or the point the customer chose at checkout while no order was sent (K5),
 * with only the data the customer may see (invariant 3). The caller authorizes the customer; the port does not.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface CustomerPickupPointReader
{
    /**
     * The customer-visible pickup points of the order's shipments.
     *
     * @param int $orderId id of the Sylius order
     *
     * @return array<int, non-empty-list<CustomerPickupPoint>> Sylius shipment id => its distinct points (one per point,
     *                                                          oldest order first), ordered by shipment id; a shipment
     *                                                          without a point to show is left out
     */
    public function pointsOfOrder(int $orderId): array;
}
