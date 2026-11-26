<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

/**
 * Result of one ShipmentTrackingWriter::writeIfEmpty() call (R6 S4, ADR-0013 F4, F6).
 *
 * @internal
 */
enum TrackingWrite: string
{
    /** The empty tracking field now holds the waybill. */
    case Written = 'written';

    /** The field already held exactly this waybill; nothing was written. */
    case AlreadySet = 'already_set';

    /** The field holds another value, which is kept (F4: never overwritten). */
    case KeptOther = 'kept_other';

    /** No such shipment, or its state is neither `ready` nor `shipped` (F6). */
    case NotEligible = 'not_eligible';
}
