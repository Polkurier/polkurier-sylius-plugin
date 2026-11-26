<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * One automatic status check of a created Polkurier order, as the cron run (SyncDueShipmentStatuses) asks for it
 * (R8 S5, ADR-0016).
 *
 * Application-layer seam between the run, which owns pacing and the stop rules of a whole pass, and the use case
 * that checks one order (RefreshShipmentStatus). The run hands over a gate that the check asks, with the API host
 * of the order's profile, right before calling the API; that is where the run waits for its next request slot and
 * where it refuses hosts it has stopped.
 *
 * @internal
 */
interface DueStatusChecker
{
    /**
     * Checks one due order and stores what it found, without an audit row (ADR-0016 Q6).
     *
     * Never throws for API, transport or configuration failures: they are reported (and, except a rate limit, recorded
     * as a failed check). Only a failure of the store's write propagates.
     *
     * @param DueStatusCheck         $due     the order as the due list gave it; its channel's profile is used
     * @param \Closure(string): bool $mayCall asked with the API host right before the call; false refuses the check (Stopped)
     *
     * @return StatusRefreshReport outcome, the host asked for and what the check found
     */
    public function checkDue(DueStatusCheck $due, \Closure $mayCall): StatusRefreshReport;
}
