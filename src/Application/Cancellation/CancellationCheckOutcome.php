<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Outcome of one admin check of an unknown cancellation (R6b, CheckCancellation, G5).
 *
 * @internal
 */
enum CancellationCheckOutcome: string
{
    /** get_orders shows the order cancelled (status A); the shipment is back to draft. */
    case Cancelled = 'cancelled';

    /** get_orders shows the order active; the shipment is back to created. */
    case StillActive = 'still_active';

    /** No order with the attempt's pair and number was found; nothing changes. */
    case NotFound = 'not_found';

    /** A truncated page or more than one order with the number; nothing changes. */
    case Ambiguous = 'ambiguous';

    /** The check failed or the profile no longer matches; recorded, nothing else changes. */
    case Failed = 'failed';

    /** Refused before calling or recording anything; see CancellationCheckRefusal. */
    case Refused = 'refused';
}
