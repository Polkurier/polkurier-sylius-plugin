<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;

/**
 * Fresh read of the Sylius order and shipment states of one shipment (SEC-2, audit finding L-7, ADR-0014 D1, D2).
 *
 * CreateShipment asks it inside the shipment lock, right before claiming the attempt: the pickup check before
 * may take up to 55 s, during which the order can be cancelled or the shipment marked as shipped in Sylius.
 * Implementations must read the current database state, not an entity loaded earlier in the request.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentEligibilityReader
{
    /**
     * Eligibility of the shipment for a Polkurier order by the current Sylius states.
     *
     * @param int $shipmentId id of the Sylius shipment
     *
     * @return DraftEligibility Closed as well when the shipment or its order does not exist
     */
    public function eligibility(int $shipmentId): DraftEligibility;
}
