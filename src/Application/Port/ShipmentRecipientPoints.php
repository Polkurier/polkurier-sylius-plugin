<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;

/**
 * Recipient pickup point the customer chose in the checkout for a shipment (ADR-0009), as stored
 * in polkurier_shipment_pickup_point.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentRecipientPoints
{
    /**
     * The frozen point with its network, country, environment and simulated flag, so the draft can
     * check that it still fits the shipment (ADR-0011 P11). One query.
     *
     * @param int $shipmentId Sylius shipment id
     *
     * @return RecipientPoint|null null when no point was chosen or the stored row is not a valid point
     */
    public function pointFor(int $shipmentId): ?RecipientPoint;
}
