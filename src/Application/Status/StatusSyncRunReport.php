<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * Summary of one run of SyncDueShipmentStatuses (R8 S5), for the console command and the run's log line.
 *
 * Counters and codes only: channel codes, environments and API hosts, never order data, API texts or credentials.
 *
 * @internal
 */
final class StatusSyncRunReport
{
    /**
     * @param StatusSyncStop       $stop             why the run ended
     * @param string               $correlationId    correlation id of the run, also in every log line of it
     * @param bool                 $simulated        whether the run handled the orders of the mock transport
     * @param int                  $due              due orders listed for this run (at most the batch limit)
     * @param int                  $checked          checks that stored a status
     * @param int                  $changed          of those, checks whose status code changed
     * @param int                  $waybillsFilled   of those, checks that brought the first waybill of an order
     * @param int                  $failed           checks recorded as failed, or deferred by a rate limit
     * @param int                  $skipped          orders refused without a call (busy, no longer due, stopped host or profile)
     * @param array<string, int>   $dueByProfile     due orders per "channel/environment" (also for a dry run)
     * @param array<string, string> $stoppedHosts    API host => StatusCheckFailure value that stopped it in this run
     * @param list<string>         $stoppedProfiles  "channel/environment" pairs stopped by an authentication failure
     */
    public function __construct(
        public readonly StatusSyncStop $stop,
        public readonly string $correlationId,
        public readonly bool $simulated,
        public readonly int $due = 0,
        public readonly int $checked = 0,
        public readonly int $changed = 0,
        public readonly int $waybillsFilled = 0,
        public readonly int $failed = 0,
        public readonly int $skipped = 0,
        public readonly array $dueByProfile = [],
        public readonly array $stoppedHosts = [],
        public readonly array $stoppedProfiles = [],
    ) {
    }

    /**
     * Whether the run was degraded: an API host was stopped (rate limit or a series of failures) or a profile was
     * stopped (authentication failure). Such a run left orders unchecked for a reason a cron monitor should see; a run
     * whose only problem is single failed checks is not degraded.
     */
    public function isDegraded(): bool
    {
        return [] !== $this->stoppedHosts || [] !== $this->stoppedProfiles;
    }

    /** Orders of the batch the run did not get to (time limit, stopped hosts or a store failure). */
    public function notReached(): int
    {
        return StatusSyncStop::DryRun === $this->stop ? 0 : max(0, $this->due - $this->checked - $this->failed - $this->skipped);
    }
}
