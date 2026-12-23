<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * Why a run of SyncDueShipmentStatuses ended (R8 S5, ADR-0016).
 *
 * @internal
 */
enum StatusSyncStop: string
{
    /** Every due order of the batch was handled (checked, failed or skipped); hosts stopped meanwhile are in the report. */
    case Completed = 'completed';

    /** --dry-run: the due orders were only counted; nothing was called or written. */
    case DryRun = 'dry_run';

    /** `polkurier_sylius.status_sync.enabled` is false. */
    case Disabled = 'disabled';

    /** Another run holds the run lock; this one did nothing. */
    case AlreadyRunning = 'already_running';

    /** The time limit of the run was reached before the batch was done. */
    case TimeLimit = 'time_limit';

    /** The due orders could not be read or a result could not be written (database), or the run lock could not be taken because its store is unavailable; the run stopped at once. */
    case StoreFailure = 'store_failure';
}
