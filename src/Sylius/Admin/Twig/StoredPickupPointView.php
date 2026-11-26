<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * The pickup point stored for a shipment, as the admin order page shows it (ADR-0009, decision 15).
 *
 * Built by OrderPickupPointRuntime from the frozen row of a placed order. Unlike the checkout summary
 * it is not filtered by the current rules: the admin sees what the customer chose, flagged when it is
 * simulated or confirmed under the sandbox account. A null point means the row exists but its columns
 * no longer make a valid point (edited outside the plugin); the page then warns instead of failing.
 *
 * @internal
 */
final readonly class StoredPickupPointView
{
    /**
     * @param PickupPoint|null    $point       stored point, null when the row is unreadable
     * @param bool                $simulated   whether the point came from the simulated catalog of the mock transport
     * @param ApiEnvironment|null $environment API environment the point was confirmed under
     */
    public function __construct(
        public ?PickupPoint $point,
        public bool $simulated,
        public ?ApiEnvironment $environment,
    ) {
    }

    /** Whether the point was confirmed under the sandbox account, which the page flags. */
    public function isSandbox(): bool
    {
        return ApiEnvironment::Sandbox === $this->environment;
    }
}
