<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

/**
 * How fetching the pickup windows of a draft ended (ADR-0011 P10).
 *
 * @internal
 */
enum PickupWindowsOutcome: string
{
    /** The API answered; the result is cached. */
    case Fetched = 'fetched';

    /** A cached answer for the same query was reused; no API call. */
    case Cached = 'cached';

    /** The service needs no pickup date or hours, or no courier is ordered; no API call. */
    case NotNeeded = 'not_needed';

    /** The draft has errors outside the pickup (e.g. sender postcode), so the query would be wrong; no API call. */
    case NotReady = 'not_ready';

    /** The call failed; the report carries the error category and correlation id. */
    case Failed = 'failed';
}
