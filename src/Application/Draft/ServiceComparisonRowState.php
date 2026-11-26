<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * What the valuation said about one candidate service of a comparison (ADR-0014 W6-D7): Priced, Unavailable (the
 * account may not use it for this shipment) or NotQuoted (the API did not list it).
 *
 * @internal
 */
enum ServiceComparisonRowState: string
{
    case Priced = 'priced';
    case Unavailable = 'unavailable';
    case NotQuoted = 'not_quoted';
}
