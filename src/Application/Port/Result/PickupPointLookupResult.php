<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * Answer of PickupPointDirectory for one point id.
 *
 * Carries the point only when it was found; `simulated` is true when the mock transport answered, so
 * the checkout can label the point and never let it pass under the `http` transport (ADR-0009,
 * decision 16). `acceptsParcels` tells whether a sender may drop parcels off at the found point (the
 * `send` flag of `get_courier_point`, which the service always sends, ADR-0037); an adapter that cannot
 * tell leaves the default true.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class PickupPointLookupResult
{
    private function __construct(
        public readonly PickupPointLookupOutcome $outcome,
        public readonly ?PickupPoint $point,
        public readonly bool $simulated,
        public readonly bool $acceptsParcels,
    ) {
    }

    /**
     * @param PickupPoint $point          the point the carrier knows
     * @param bool        $simulated      whether the mock transport answered
     * @param bool        $acceptsParcels whether a sender may drop parcels off there (`send`)
     */
    public static function found(PickupPoint $point, bool $simulated, bool $acceptsParcels = true): self
    {
        return new self(PickupPointLookupOutcome::Found, $point, $simulated, $acceptsParcels);
    }

    public static function notFound(bool $simulated): self
    {
        return new self(PickupPointLookupOutcome::NotFound, null, $simulated, false);
    }

    public static function rejected(bool $simulated): self
    {
        return new self(PickupPointLookupOutcome::Rejected, null, $simulated, false);
    }
}
