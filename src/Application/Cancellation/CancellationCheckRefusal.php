<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Why CheckCancellation refused before calling or recording anything (R6b).
 *
 * @internal
 */
enum CancellationCheckRefusal: string
{
    /** The row is not cancel_unknown (or stale cancelling), or the posted external_order_id is not the row's. */
    case NotCancelUnknown = 'not_cancel_unknown';

    /** Another operation on the shipment holds the lock. */
    case Busy = 'busy';

    /** Less than 30 s since the last check, or since the cancel attempt on the http transport (G6). */
    case TooSoon = 'too_soon';

    /** The row changed before the check could be recorded. */
    case Conflict = 'conflict';
}
