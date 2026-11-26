<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

/**
 * Outcome of one admin request for the label of a created order (R7, FetchLabel, ADR-0015 "Mapowanie wyników").
 *
 * @internal
 */
enum LabelFetchOutcome: string
{
    /** A PDF label is in the report, to be sent to the admin as it is. */
    case Fetched = 'fetched';

    /** The service refused: the label is not ready yet, the order is cancelled or not on this account. */
    case Unavailable = 'unavailable';

    /** The carrier is set to another format than PDF on the Polkurier account. */
    case UnsupportedFormat = 'unsupported_format';

    /** The call failed (rate limit, authentication, network, 5xx, malformed file), or the profile no longer matches. */
    case Failed = 'failed';

    /** Refused before calling or recording anything; see LabelFetchRefusal. */
    case Refused = 'refused';
}
