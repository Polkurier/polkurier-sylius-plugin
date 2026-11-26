<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

/**
 * Why FetchLabel refused before calling or recording anything (R7, ADR-0015 Q5).
 *
 * @internal
 */
enum LabelFetchRefusal: string
{
    /** The shipment has no order in state `created` (draft, unknown, cancelling, cancelled, no order number). */
    case NotCreated = 'not_created';

    /** The posted external_order_id is not the one of the shipment's order any more. */
    case Stale = 'stale';

    /** Another label request for the shipment holds the lock. */
    case Busy = 'busy';

    /** The order vanished from the shipment before the call could be recorded. */
    case Conflict = 'conflict';
}
