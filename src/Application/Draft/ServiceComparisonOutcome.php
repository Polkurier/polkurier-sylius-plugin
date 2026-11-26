<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * How comparing the services of a shipment draft ended (ADR-0014 W6-D7).
 *
 * Compared: the API listed prices; NoValuation: it listed nothing; NoCandidates: the account offers no service to
 * compare; NotComparable: the draft has an error that holds for every service, nothing was sent; Failed: the API,
 * the configuration or the wire format failed.
 *
 * @internal
 */
enum ServiceComparisonOutcome: string
{
    case Compared = 'compared';
    case NoValuation = 'no_valuation';
    case NoCandidates = 'no_candidates';
    case NotComparable = 'not_comparable';
    case Failed = 'failed';
}
