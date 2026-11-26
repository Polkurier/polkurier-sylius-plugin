<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

/**
 * Outcome of the admin resolution of an unknown cancellation (R6b, ResolveCancellation, G7).
 *
 * @internal
 */
enum ResolveCancellationOutcome: string
{
    /** Declared cancelled; the shipment is back to draft and the order is in history. */
    case Cancelled = 'cancelled';

    /** Declared still active; the shipment is back to created. */
    case StillActive = 'still_active';

    /** Refused before recording anything; see ResolveCancellationRefusal. */
    case Refused = 'refused';
}
