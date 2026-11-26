<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * A Polkurier service that a shipping method of a channel may be mapped to: either a delivery to a
 * recipient pickup point known to the map widget (ADR-0008, decision 4) or a door-to-door courier
 * service (ADR-0011 P8).
 *
 * Built by MappableServices from the stored carrier list snapshots only; `environments` lists the
 * accounts of the channel whose snapshot offers the service. `requiresPoint` is what the mapping
 * stores as `requires_point` when the admin picks this option; it is never taken from the request.
 *
 * @internal
 */
final class MappableService
{
    /**
     * @param bool                 $requiresPoint true for a pickup point service, false for a courier service
     * @param string|null          $provider      map widget provider derived from PointServiceRegistry; null for a courier service
     * @param list<ApiEnvironment> $environments  accounts whose snapshot offers the service
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly bool $requiresPoint,
        public readonly ?string $provider,
        public readonly array $environments,
    ) {
    }
}
