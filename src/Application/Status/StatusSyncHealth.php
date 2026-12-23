<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

/**
 * Whether the automatic status checks look alive, for the admin's status card (R8 S6).
 *
 * Built by StatusSyncHealthCheck from the newest recorded run. `stale` means the checks are enabled but no run ended
 * within StatusSyncHealthCheck::STALE_AFTER_SECONDS: the cron is most likely missing or failing.
 *
 * @internal
 */
final class StatusSyncHealth
{
    /**
     * @param bool                       $enabled `status_sync.enabled`
     * @param RecordedStatusSyncRun|null $lastRun newest run of the transport; null when none is recorded
     * @param bool                       $stale   enabled, and no run or the newest one ended too long ago
     * @param bool                       $unreadable the runs could not be read, so neither $lastRun nor $stale says anything
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly ?RecordedStatusSyncRun $lastRun,
        public readonly bool $stale,
        public readonly bool $unreadable = false,
    ) {
    }
}
