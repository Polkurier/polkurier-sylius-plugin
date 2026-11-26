<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Outcome of one admin "cancel the Polkurier order" action (R6b, CancelShipment).
 *
 * @internal
 */
enum CancelOutcome: string
{
    /** Polkurier confirmed the cancellation; the shipment is back to draft and the order is in history. */
    case Cancelled = 'cancelled';

    /** Nothing left the plugin; the order stays created. */
    case NotSent = 'not_sent';

    /** Polkurier answered VALIDATION_ERROR, which proves nothing changed; the order stays created. */
    case Rejected = 'rejected';

    /** The order may be cancelled; the shipment is cancel_unknown until a check or the admin's resolution. */
    case Unknown = 'unknown';

    /** Refused before anything was recorded or sent; see CancelRefusal. */
    case Refused = 'refused';
}
