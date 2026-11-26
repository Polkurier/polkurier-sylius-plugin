<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Aggregate weight of the units of one shipment, as returned by ShipmentWeights.
 *
 * Weights are in the unit the shop stores on variants (no unit in Sylius). A unit counts as missing
 * when its variant has no weight or a weight of zero or less; such units add nothing to the total.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class WeightSummary
{
    /**
     * @param int   $units                 number of units in the shipment
     * @param int   $unitsWithoutWeight    units whose variant has no positive weight
     * @param float $totalWeight           sum of the positive variant weights over all units
     */
    public function __construct(
        public readonly int $units,
        public readonly int $unitsWithoutWeight,
        public readonly float $totalWeight,
    ) {
    }

    /** True when the shipment has units and every one of them carries a weight (D5). */
    public function isComplete(): bool
    {
        return $this->units > 0 && 0 === $this->unitsWithoutWeight;
    }
}
