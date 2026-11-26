<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * Why RefreshShipmentStatus refused before calling or recording anything (R8); NotDue and Stopped come only from
 * the automatic check of the cron run (S5).
 *
 * @internal
 */
enum StatusRefreshRefusal: string
{
    /** The active row is not `created`, or the posted external_order_id is not the row's. */
    case NotCreated = 'not_created';

    /** Another operation on the shipment holds the lock. */
    case Busy = 'busy';

    /** Less than RefreshShipmentStatus::MIN_INTERVAL_SECONDS since the last manual refresh (ADR-0016 Q5). */
    case TooSoon = 'too_soon';

    /** The row changed before the refresh could be recorded. */
    case Conflict = 'conflict';

    /** Automatic check only: the order is no longer due (checked meanwhile, or its automatic checks stopped). */
    case NotDue = 'not_due';

    /** Automatic check only: the run refused the call (host stopped, request budget or time used up). */
    case Stopped = 'stopped';
}
