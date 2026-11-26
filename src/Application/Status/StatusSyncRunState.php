<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * Mutable bookkeeping of one run of SyncDueShipmentStatuses: counters, stopped hosts and profiles, the time of the
 * last API call (pacing) and the deadline. Created per run and never shared, so the service itself stays stateless.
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
