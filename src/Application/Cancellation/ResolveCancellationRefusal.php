<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Why ResolveCancellation refused before recording anything (R6b, G7).
 *
 * @internal
 */
enum ResolveCancellationRefusal: string
{
    /** The row is not cancel_unknown (or stale cancelling), or the posted external_order_id is not the row's. */
    case NotCancelUnknown = 'not_cancel_unknown';

    /** Another operation on the shipment holds the lock. */
    case Busy = 'busy';

    /** The admin did not confirm having checked the Polkurier panel. */
    case NotAcknowledged = 'not_acknowledged';

    /** The row changed meanwhile. */
    case Conflict = 'conflict';
}
