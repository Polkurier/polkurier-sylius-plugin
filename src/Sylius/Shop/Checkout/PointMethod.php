<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

/**
 * A shipping method that delivers to a pickup point in a channel: the Polkurier service it is mapped
 * to and the map widget provider listing that service's points (null when the installation does not
 * know the service; such a method cannot be satisfied and blocks the checkout, ADR-0009, decision 10).
 *
 * @internal
 */
final class PointMethod
{
    public function __construct(
        public readonly string $serviceCode,
        public readonly ?string $provider,
    ) {
    }
}
