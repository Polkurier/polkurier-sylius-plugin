<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * One shipment of an order whose pickup point requirement is not met, with the reason.
 *
 * @internal
 */
final class PickupPointViolation
{
    public function __construct(
        public readonly ShipmentInterface $shipment,
        public readonly PickupPointViolationReason $reason,
    ) {
    }
}
