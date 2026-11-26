<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;

/**
 * Parcel entered by the admin in a stored draft; replaces the template dimensions and the computed
 * weight as a whole (ADR-0011 D5: the admin sees the source and may change it).
 *
 * Values are not validated here: the draft runs them through ShipmentRequestValidator like any
 * other parcel, so the admin sees the same problems as for a computed one.
 *
 * @internal
 */
final class ParcelOverride
{
    public function __construct(
        public readonly int $lengthCm,
        public readonly int $widthCm,
        public readonly int $heightCm,
        public readonly int $weightGrams,
        public readonly int $amount = 1,
        public readonly PackType $packType = PackType::Standard,
    ) {
    }
}
