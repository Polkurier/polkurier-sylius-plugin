<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * What the admin's "quote" action on a shipment draft ended with (ADR-0011, decisions 5 and 9).
 *
 * The first four mirror ValuationOutcome (an API answer); NotSendable means the draft still had
 * errors and nothing was sent; Failed means the call or its preparation failed (categorized).
 *
 * @internal
 */
enum DraftQuoteOutcome: string
{
    case Priced = 'priced';
    case CannotCarry = 'cannot_carry';
    case Unavailable = 'unavailable';
    case NoValuation = 'no_valuation';
    case NotSendable = 'not_sendable';
    case Failed = 'failed';
}
