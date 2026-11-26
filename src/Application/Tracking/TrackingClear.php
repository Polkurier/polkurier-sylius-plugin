<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

/**
 * Result of one ShipmentTrackingWriter::clearIfMatches() call after a cancelled order (R6b, ADR-0013 F14, G11).
 *
 * @internal
 */
enum TrackingClear: string
{
    /** The field held exactly the waybill of the cancelled order and is now empty. */
    case Cleared = 'cleared';

    /** The field is empty or holds another value; nothing was changed. */
    case NotOurs = 'not_ours';

    /** The field holds the waybill but the shipment is `shipped`; it is kept (F14). */
    case Shipped = 'shipped';

    /** No such shipment. */
    case NotEligible = 'not_eligible';
}
