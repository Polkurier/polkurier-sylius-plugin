<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * What a valuation said about the requested service.
 *
 * Only Priced carries prices: the API quotes 0 when the service cannot carry the shipment, and
 * a quote the account cannot use is not a price the admin can order at (docs/api-contracts.md §6.4).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
enum ValuationOutcome: string
{
    /** `shipment` and `available` are both true. */
    case Priced = 'priced';

    /** `shipment` is false: the service cannot carry these parcels (weight, size, route). */
    case CannotCarry = 'cannot_carry';

    /** `available` is false: the account may not use the service for this order. */
    case Unavailable = 'unavailable';

    /** `EMPTY_VALUATION` (28): the parameters exceed what any carrier takes. */
    case NoValuation = 'no_valuation';
}
