<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * One entry of `packs[]`: dimensions in whole centimetres and weight in grams.
 *
 * Grams keep the weight an integer inside the plugin; the request mapper converts to the kilograms
 * the API expects. $amount multiplies identical parcels (at most 99, PDF); carriers that price per
 * consignment charge it once. Values are not checked here — ShipmentRequestValidator reports them.
 *
 * @internal
 */
final class Parcel
{
    /**
     * @param int      $lengthCm    length in centimetres
     * @param int      $widthCm     width in centimetres
     * @param int      $heightCm    height in centimetres
     * @param int      $weightGrams weight of one parcel in grams
     * @param int      $amount      number of identical parcels
     * @param PackType $type        parcel type
     */
    public function __construct(
        private readonly int $lengthCm,
        private readonly int $widthCm,
        private readonly int $heightCm,
        private readonly int $weightGrams,
        private readonly int $amount = 1,
        private readonly PackType $type = PackType::Standard,
    ) {
    }

    public function getLengthCm(): int
    {
        return $this->lengthCm;
    }

    public function getWidthCm(): int
    {
        return $this->widthCm;
    }

    public function getHeightCm(): int
    {
        return $this->heightCm;
    }

    public function getWeightGrams(): int
    {
        return $this->weightGrams;
    }

    /** Weight in kilograms as sent in `packs[].weight`. */
    public function getWeightKg(): float
    {
        return $this->weightGrams / 1000;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getType(): PackType
    {
        return $this->type;
    }
}
