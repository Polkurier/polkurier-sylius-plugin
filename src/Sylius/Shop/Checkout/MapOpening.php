<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Polkurier\SyliusPlugin\Application\Port\Result\MapToken;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Result of opening the points map for a cart shipment: when ready, what the browser needs to start
 * the widget (token, provider, country to centre on) and the environment whose map host serves it.
 *
 * @internal
 */
final class MapOpening
{
    public function __construct(
        public readonly PickupPointActionOutcome $outcome,
        public readonly ?MapToken $token = null,
        public readonly ?string $provider = null,
        public readonly ?string $countryCode = null,
        public readonly ?ApiEnvironment $environment = null,
    ) {
    }
}
