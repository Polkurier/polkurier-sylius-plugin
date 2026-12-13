<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Why StartAdditionalOrder detached nothing (ADR-0024); the value is part of the flash translation key. In every case
 * nothing was recorded and no API was called.
 *
 * @internal
 */
enum StartAdditionalOrderRefusal: string
{
    /** Order submission is switched off (`order_submission.enabled: false`, H14): an additional order could not be created anyway. */
    case Disabled = 'disabled';

    /** Another request holds the lock of this shipment. */
    case Busy = 'busy';

    /**
     * The shipment's slot does not hold an effectively `created` order with the posted external_order_id (H2): no
     * order, a draft, an attempt in flight or unknown, a cancellation in progress, an unreadable row, a detached order
     * or an order of another shipment.
     */
    case NotCreated = 'not_created';

    /** The order's last read status is `A`, cancelled in Polkurier (H3): it goes to history instead. */
    case RemotelyCancelled = 'remotely_cancelled';

    /** The admin did not tick the confirmation. */
    case NotConfirmed = 'not_confirmed';

    /** The Sylius order or shipment state no longer allows a Polkurier order (ADR-0014 D1). */
    case NotEditable = 'not_editable';

    /** The detach lost a race: the order changed between the read and the write. */
    case Conflict = 'conflict';
}
