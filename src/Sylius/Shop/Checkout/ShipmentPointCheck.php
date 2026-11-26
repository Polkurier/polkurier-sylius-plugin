<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * State of the pickup point of one cart shipment for a point method: the stored point, if readable,
 * and why it does not satisfy the method yet (null when it does). Built by PickupPointRequirement for
 * the point block of the checkout.
 *
 * @internal
 */
final class ShipmentPointCheck
{
    public function __construct(
        public readonly PointMethod $method,
        public readonly ?PickupPoint $point,
        public readonly bool $simulated,
        public readonly ?PickupPointViolationReason $reason,
    ) {
    }
}
