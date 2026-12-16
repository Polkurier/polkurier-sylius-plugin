<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * The pickup point of one Sylius shipment as the customer may see it after the order was placed (ADR-0035, R4c).
 *
 * Built by CustomerPickupPointReader from the point a sent Polkurier order goes to, or from the point frozen at checkout
 * while no order was sent (K5). Carries only what the customer's page and e-mail show: the point itself, whether the
 * mock transport confirmed it, whether the shop changed the customer's choice and whether the order's channel shows
 * carrier logos (K13). Never the environment.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class CustomerPickupPoint
{
    /**
     * @param PickupPoint $point            network, id, name and address the parcel goes to
     * @param bool        $simulated        whether the mock transport confirmed the point or the order (shown with a
     *                                      "simulation" badge)
     * @param bool        $carrierLogoShown whether the order's channel turned carrier logos on (`carrier_logos_enabled`)
     * @param bool        $changedByShop    whether the order was sent to another point than the one chosen at checkout,
     *                                      or to a point although none was chosen (shown with a note, K5)
     */
    public function __construct(
        public readonly PickupPoint $point,
        public readonly bool $simulated,
        public readonly bool $carrierLogoShown,
        public readonly bool $changedByShop = false,
    ) {
    }
}
