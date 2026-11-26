<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * How the admin's attempt to set the recipient pickup point of a draft ended (ADR-0011 P11).
 *
 * @internal
 */
enum RecipientPointChangeOutcome: string
{
    /** The point was confirmed and stored with the draft. */
    case Saved = 'saved';

    /** The directory knows no such point of the service's network; nothing was stored. */
    case NotFound = 'not_found';

    /** The directory refused the request or its answer; nothing was stored. */
    case Rejected = 'rejected';

    /** The point exists but does not fit the shipment (e.g. another country than the delivery address). */
    case Unfit = 'unfit';

    /** The lookup failed (configuration, transport, API error); nothing was stored. */
    case Failed = 'failed';
}
