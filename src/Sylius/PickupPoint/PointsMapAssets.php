<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\PickupPoint;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Where the checkout and the admin shipment draft load the Polkurier points map widget from, per API
 * environment (`polkurier_sylius.points_map`, ADR-0009 decision 6, ADR-0012).
 *
 * A map token works only on the map host of the environment that issued it, so the pickup point
 * components (shop checkout and admin draft) pick the files and the widget's `baseUrl` by the
 * environment of the token's profile. The values are validated by the bundle configuration. Both
 * components hand them to the plugin's static script `public/checkout-pickup-point.js` in the browser
 * event MAP_EVENT.
 *
 * @internal
 */
final class PointsMapAssets
{
    /**
     * Browser event (bubbling from the component) asking the plugin's script to open the map widget;
     * its detail carries `methodCode`, `token`, `provider`, `country`, `script`, `stylesheet` and `baseUrl`.
     */
    public const MAP_EVENT = 'polkurier:pickup-point:map';

    /**
     * @param array<string, array{script: string, stylesheet: string, base_url: string}> $environments by ApiEnvironment value
     */
    public function __construct(
        private readonly array $environments,
    ) {
    }

    /**
     * Widget files and points host of one environment.
     *
     * @param ApiEnvironment $environment environment of the profile that issued the map token
     *
     * @return array{script: string, stylesheet: string, baseUrl: string}
     *
     * @throws \LogicException when the configuration has no entry for the environment
     */
    public function forEnvironment(ApiEnvironment $environment): array
    {
        $entry = $this->environments[$environment->value] ?? throw new \LogicException(sprintf('No points map is configured for the "%s" environment.', $environment->value));

        return ['script' => $entry['script'], 'stylesheet' => $entry['stylesheet'], 'baseUrl' => $entry['base_url']];
    }
}
