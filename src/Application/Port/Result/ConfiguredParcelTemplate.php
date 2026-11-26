<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;

/**
 * Default parcel template of a channel as returned by ShippingConfiguration (ADR-0011 D5):
 * dimensions in whole centimetres and the fallback weight in grams.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ConfiguredParcelTemplate
{
    /**
     * @param string       $name         admin label of the template
     * @param ShipmentType $shipmentType shipment type sent as `shipmenttype`
     * @param PackType     $packType     pack type of the parcel
     * @param int          $lengthCm     length in centimetres
     * @param int          $widthCm      width in centimetres
     * @param int          $heightCm     height in centimetres
     * @param int          $weightGrams  weight used when the variants do not all carry one
     */
    public function __construct(
        public readonly string $name,
        public readonly ShipmentType $shipmentType,
        public readonly PackType $packType,
        public readonly int $lengthCm,
        public readonly int $widthCm,
        public readonly int $heightCm,
        public readonly int $weightGrams,
    ) {
    }
}
