<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

/**
 * Why a bulk run did not go through all its rows (ADR-0028 K4, K10, K12).
 *
 * @internal
 */
enum BulkStop: string
{
    /** Another bulk run holds the global lock; nothing was started. */
    case AlreadyRunning = 'already_running';

    /** The time budget was used up; the remaining rows were not started. */
    case TimeBudget = 'time_budget';

    /** The host failed (timeout, 5xx, 429 or a local refusal of the host guard). */
    case HostFailure = 'host_failure';

    /** A row ended with an uncertain outcome, or an unexpected failure made going on unsafe. */
    case Unknown = 'unknown';

    /** Order submission is switched off. */
    case Disabled = 'disabled';
}
