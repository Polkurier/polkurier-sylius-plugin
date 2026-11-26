<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Type of a single parcel sent as `packs[].type` (PDF v1.14 table PACK_TYPE, SDK `PackTypeEnum`).
 *
 * The service answers `PARAMETER_INVALID` for an unknown value since API 1.14, so only these cases
 * can reach the wire; `ST` is the standard parcel and the API default.
 *
 * @internal
 */
enum PackType: string
{
    case Standard = 'ST';
    case NonStandard = 'NST';
    case QuarterPallet = 'VP';
    case HalfPallet = 'PPAL';
    case Pallet = 'PAL';
    case Long = 'DLU';
    case Pallet120x100 = 'EUR2';
    case Pallet150x150 = 'PA15';
}
