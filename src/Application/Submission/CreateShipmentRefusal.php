<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Why CreateShipment refused to claim an attempt (R6, ADR-0013). In every case nothing was recorded
 * and no request was sent.
 *
 * @internal
 */
enum CreateShipmentRefusal: string
{
    /** Submission is switched off for the http transport (D7). */
    case Disabled = 'disabled';

    /** Another request holds the lock of this shipment, or the lock could not be kept until the attempt was recorded. */
    case Busy = 'busy';

    /** The order or the Sylius shipment is in a state that does not allow a Polkurier order (ADR-0014 D1), also when re-read in the lock (SEC-2, L-7). */
    case NotEditable = 'not_editable';

    /** The Sylius shipment is already marked as shipped and the admin did not acknowledge it (ADR-0014 D2). */
    case ShippedNotAcknowledged = 'shipped_not_acknowledged';

    /** The shipment already left the `draft` state. */
    case NotDraft = 'not_draft';

    /** The draft still has blocking errors. */
    case NotSendable = 'not_sendable';

    /** The request differs from the one the admin confirmed. */
    case Changed = 'changed';

    /** The order is not paid, the request has no cash on delivery and the admin did not acknowledge it (ADR-0013 change 2026-11-27). */
    case UnpaidNotAcknowledged = 'unpaid_not_acknowledged';

    /**
     * The shipment has other live orders (ADR-0024) and the admin did not confirm an additional order against exactly
     * that set, e.g. a confirmation form loaded before a detach was posted again.
     */
    case AdditionalNotAcknowledged = 'additional_not_acknowledged';

    /** The transport, environment or account of the channel differs from the one the admin confirmed (SEC-2, M-2). */
    case AccountChanged = 'account_changed';

    /** The channel profile could not be resolved (a configuration failure is attached). */
    case Configuration = 'configuration';

    /** The chosen pickup window is no longer offered. */
    case PickupWindowGone = 'pickup_window_gone';

    /** The pickup windows could not be re-fetched (an API failure is attached). */
    case PickupCheckFailed = 'pickup_check_failed';

    /** The claim lost a race: the draft changed or another attempt was claimed meanwhile. */
    case Conflict = 'conflict';
}
