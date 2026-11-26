<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Unit of the Sylius product variant weight in a channel (ADR-0011 D5, slice P9).
 *
 * Sylius stores variant weights as unitless numbers; the channel shipping defaults say how to read
 * them, and the shipment draft converts the sum to the grams the Polkurier API expects. Kilograms are
 * the built-in reading, matching the Sylius sample data and the pre-P9 behaviour.
 *
 * @internal
 */
enum WeightUnit: string
{
    case Kilogram = 'kg';
    case Gram = 'g';

    /** Grams in one unit, the multiplier from a summed variant weight to `packs[].weight` grams. */
    public function gramsPerUnit(): int
    {
        return match ($this) {
            self::Kilogram => 1000,
            self::Gram => 1,
        };
    }
}
