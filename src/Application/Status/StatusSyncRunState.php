<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Mutable bookkeeping of one run of SyncDueShipmentStatuses: counters, stopped hosts and profiles, the profiles set
 * aside with the slots they freed, the orders already listed, the time of the last API call (pacing) and the deadline.
 * Created per run and never shared, so the service itself stays stateless.
 *
 * @internal
 */
final class StatusSyncRunState
{
    public int $checked = 0;

    public int $changed = 0;

    public int $waybillsFilled = 0;

    public int $failed = 0;

    public int $skipped = 0;

    /** @var array<string, string> API host => StatusCheckFailure value that stopped it */
    public array $stoppedHosts = [];

    /** @var array<string, true> "channel/environment" pairs stopped by an authentication failure */
    public array $stoppedProfiles = [];

    /**
     * Profiles whose orders the run no longer hands to the checker and leaves out of later lists: stopped by an
     * authentication failure, or served by a host this run stopped (a check of the profile stopped it, or the gate
     * refused one of its orders because of it). Unlike $stoppedProfiles, internal only and never reported.
     *
     * @var array<string, array{string, ApiEnvironment}> "channel/environment" => channel code and environment
     */
    public array $setAsideProfiles = [];

    /** @var array<string, true> external_order_ids listed in any list of this run, so a later list never repeats them */
    public array $seen = [];

    /** Orders of the current list skipped because of a stopped profile or host; their slots go to the next list. */
    public int $freedSlots = 0;

    /** @var array<string, int> transport or 5xx failures in a row per API host */
    public array $hostFailures = [];

    /** Unix time (with microseconds) of the last API call the gate allowed. */
    public ?float $lastCallAt = null;

    /** Set by the gate when waiting for the next request slot would pass the deadline. */
    public bool $outOfTime = false;

    public function __construct(public readonly float $deadline)
    {
    }
}
