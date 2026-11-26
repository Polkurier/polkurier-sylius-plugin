<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Why AcknowledgeRemoteCancellation recorded nothing (R8 S7); the value is part of the flash translation key.
 *
 * @internal
 */
enum AcknowledgeRemoteCancellationRefusal: string
{
    /** No active `created` order with the posted external_order_id whose last read status is `A`. */
    case NotRemotelyCancelled = 'not_remotely_cancelled';

    /** Another operation holds the shipment's lock. */
    case Busy = 'busy';

    /** The row changed between the read and the write (lost race). */
    case Conflict = 'conflict';
}
