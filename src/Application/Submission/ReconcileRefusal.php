<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Why ReconcileShipment did not check (R6 S3). In every case nothing was called and nothing was recorded.
 *
 * @internal
 */
enum ReconcileRefusal: string
{
    /** The shipment is not `unknown` (nor a stale `submitting`) with the posted external_order_id. */
    case NotUnknown = 'not_unknown';

    /** Another create, check or release of the shipment holds the lock. */
    case Busy = 'busy';

    /** The last check is younger than ReconcileShipment::MIN_INTERVAL_SECONDS (E9). */
    case TooSoon = 'too_soon';

    /** The row changed between the read and the write. */
    case Conflict = 'conflict';
}
