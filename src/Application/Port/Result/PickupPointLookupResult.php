<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * Answer of PickupPointDirectory for one point id.
 *
 * Carries the point only when it was found; `simulated` is true when the mock transport answered, so
 * the checkout can label the point and never let it pass under the `http` transport (ADR-0009,
 * decision 16).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class PickupPointLookupResult
{
    private function __construct(
        public readonly PickupPointLookupOutcome $outcome,
        public readonly ?PickupPoint $point,
        public readonly bool $simulated,
    ) {
    }

    public static function found(PickupPoint $point, bool $simulated): self
    {
        return new self(PickupPointLookupOutcome::Found, $point, $simulated);
    }

    public static function notFound(bool $simulated): self
    {
        return new self(PickupPointLookupOutcome::NotFound, null, $simulated);
    }

    public static function rejected(bool $simulated): self
    {
        return new self(PickupPointLookupOutcome::Rejected, null, $simulated);
    }
}
