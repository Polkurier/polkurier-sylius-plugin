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
    /**
     * The posted external_order_id names no live `created` order of the shipment (draft, unknown, cancelling,
     * cancelled, no order number, another shipment's or an outdated id — ADR-0024 addresses the order by its id).
     */
    case NotCreated = 'not_created';

    /** Another label request for the shipment holds the lock. */
    case Busy = 'busy';

    /** The order vanished from the shipment before the call could be recorded. */
    case Conflict = 'conflict';
}
