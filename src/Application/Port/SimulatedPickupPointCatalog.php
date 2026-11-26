<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * Fictitious pickup points the checkout offers instead of the map widget when the installation runs
 * the `mock` transport (ADR-0009, decision 16). Registered only with that transport, so its absence
 * means the real map is used.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface SimulatedPickupPointCatalog
{
    /**
     * @param string $provider map widget provider of the chosen method
     *
     * @return list<PickupPoint> empty for a provider the map widget does not know
     */
    public function simulatedPoints(string $provider): array;
}
