<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form\Model;

use Polkurier\SyliusPlugin\Application\Draft\ParcelOverride;
use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\Parcel;

/**
 * Mutable form model of one parcel row of the shipment draft form (ADR-0014 W5): the values of ShipmentDraftParcelType,
 * in the units the fields use (centimetres, grams, a pack type value).
 *
 * Belongs to ShipmentDraftFormData::$parcels. fromParcel() prefills a row with a parcel the draft sends now;
 * toOverride() turns a submitted row into the ParcelOverride the application layer stores. A row whose dimensions and
 * weight are all empty is blank (W5-D5): ShipmentDraftFormData skips it on save unless it is the only row.
 *
 * @internal
 */
final class ParcelRowData
{
    public ?int $lengthCm = null;

    public ?int $widthCm = null;

    public ?int $heightCm = null;

    /** Weight in grams; the form shows kilograms. */
    public ?int $weightGrams = null;

    public ?int $amount = 1;

    /** PackType value; an unknown value is a validation error of the row. */
    public ?string $packType = null;

    /**
     * A row prefilled with a parcel the draft sends now.
     *
     * @param Parcel $parcel parcel of the computed request (with the stored overrides applied)
     */
    public static function fromParcel(Parcel $parcel): self
    {
        $row = new self();
        $row->lengthCm = $parcel->getLengthCm();
        $row->widthCm = $parcel->getWidthCm();
        $row->heightCm = $parcel->getHeightCm();
        $row->weightGrams = $parcel->getWeightGrams();
        $row->amount = $parcel->getAmount();
        $row->packType = $parcel->getType()->value;

        return $row;
    }

    /** True when the three dimensions and the weight are all empty; the amount and the pack type do not count. */
    public function isBlank(): bool
    {
        return null === $this->lengthCm && null === $this->widthCm && null === $this->heightCm && null === $this->weightGrams;
    }

    /**
     * The row as the application layer stores it; an empty dimension or weight is 0 and an empty amount is 1, as the
     * inherited parcel shows them, and an unknown pack type is the standard one.
     */
    public function toOverride(): ParcelOverride
    {
        return new ParcelOverride(
            $this->lengthCm ?? 0,
            $this->widthCm ?? 0,
            $this->heightCm ?? 0,
            $this->weightGrams ?? 0,
            $this->amount ?? 1,
            PackType::tryFrom((string) $this->packType) ?? PackType::Standard,
        );
    }
}
