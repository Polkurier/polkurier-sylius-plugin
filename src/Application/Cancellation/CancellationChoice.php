<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;

/**
 * What the administrator declares about an unknown cancellation after looking at the Polkurier panel (R6b, G7).
 *
 * @internal
 */
enum CancellationChoice: string
{
    /** The order is cancelled in Polkurier: the shipment returns to `draft`, the order goes to history. */
    case Cancelled = 'cancelled';

    /** The order is still active in Polkurier: the shipment returns to `created`. */
    case StillActive = 'still_active';

    /** Result stored on the `resolve` attempt row. */
    public function result(): AttemptResult
    {
        return match ($this) {
            self::Cancelled => AttemptResult::Cancelled,
            self::StillActive => AttemptResult::StillActive,
        };
    }
}
