<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * Result of choosing a pickup point for a cart shipment; carries the point only when it was stored.
 *
 * @internal
 */
final class PickupPointSelection
{
    public function __construct(
        public readonly PickupPointActionOutcome $outcome,
        public readonly ?PickupPoint $point = null,
        public readonly bool $simulated = false,
    ) {
    }
}
