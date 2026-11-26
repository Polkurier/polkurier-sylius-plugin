<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\WeightSummary;

/**
 * Weight of the goods in one Sylius shipment, read in a single aggregate query over its units and
 * their variants (ADR-0011 decision 8: no N+1 while building a draft).
 *
 * Sylius stores variant weight without a unit; converting it is the caller's job (D5).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentWeights
{
    /**
     * @param int $shipmentId Sylius shipment id
     *
     * @return WeightSummary unit count, units without a positive weight and the sum of the known weights
     */
    public function summarize(int $shipmentId): WeightSummary;
}
