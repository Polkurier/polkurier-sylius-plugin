<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Where the parcel weight of a draft came from, shown to the admin (ADR-0011 D5).
 *
 * @internal
 */
enum WeightSource: string
{
    /** Sum of the variant weights; every unit had one. */
    case Variants = 'variants';

    /** Fallback weight of the default parcel template. */
    case Template = 'template';

    /** Neither: no complete variant weights and no parcel template. */
    case Missing = 'missing';

    /** Entered by the admin in the stored draft (ADR-0011 D5, P6). */
    case Manual = 'manual';
}
