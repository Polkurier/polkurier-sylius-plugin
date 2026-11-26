<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Why CancelShipment refused before recording or sending anything (R6b).
 *
 * @internal
 */
enum CancelRefusal: string
{
    /** The active row is not created, or the posted external_order_id is not the row's any more. */
    case NotCreated = 'not_created';

    /** Another create, check, release or cancel of the shipment holds the lock. */
    case Busy = 'busy';

    /** The admin did not tick the confirmation. */
    case NotConfirmed = 'not_confirmed';

    /** The recorded environment's profile no longer matches the create attempt (host, account, transport; G10, G15). */
    case Mismatch = 'mismatch';

    /** The row changed between the read and the intent record. */
    case Conflict = 'conflict';
}
