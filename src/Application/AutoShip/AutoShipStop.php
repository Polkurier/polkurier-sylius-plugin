<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\AutoShip;

/**
 * Why a cron run of the automatic "ship" ended (ADR-0034 M8), printed by the sync command and logged.
 *
 * @internal
 */
enum AutoShipStop: string
{
    /** Every due shipment was handled. */
    case Finished = 'finished';

    /** Nothing was shipped: --dry-run only counted the due shipments. */
    case DryRun = 'dry_run';

    /** Another run holds the run lock. */
    case AlreadyRunning = 'already_running';

    /** The batch limit was reached; the rest waits for the next run. */
    case BatchLimit = 'batch_limit';

    /** The time limit was reached; the rest waits for the next run. */
    case TimeLimit = 'time_limit';

    /** AutoShipPolicy::MAX_CONSECUTIVE_FAILURES ships failed in a row. */
    case ConsecutiveFailures = 'consecutive_failures';

    /** The shipper can no longer work in this process (e.g. the entity manager was closed by a failure). */
    case ShipperUnusable = 'shipper_unusable';

    /** The due shipments could not be read, or the run lock could not be taken because its store is unavailable. */
    case StoreFailure = 'store_failure';
}
