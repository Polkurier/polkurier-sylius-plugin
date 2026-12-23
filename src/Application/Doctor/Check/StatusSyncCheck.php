<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;

/**
 * Checks that the automatic status sync is enabled and its cron ran recently (StatusSyncHealthCheck).
 *
 * Disabled sync, no recorded run or a run older than StatusSyncHealthCheck::STALE_AFTER_SECONDS are warnings: the
 * cron entry of polkurier:shipments:sync-statuses is most likely missing. Runs that cannot be read are an error, because
 * nothing is known about the cron then. Looks at the runs of the active transport only.
 *
 * @internal
 */
final class StatusSyncCheck implements DiagnosticCheck
{
    public const ID = 'status_sync.cron';

    /**
     * @param bool $simulated true when the mock transport is active (its runs are kept apart from real ones)
     */
    public function __construct(
        private readonly StatusSyncHealthCheck $health,
        private readonly bool $simulated,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $health = $this->health->check($this->simulated);
        if (!$health->enabled) {
            return [new CheckResult(self::ID, CheckStatus::Warning, 'Automatic status checks are disabled (status_sync.enabled: false); statuses refresh only on demand.')];
        }
        if ($health->unreadable) {
            return [new CheckResult(self::ID, CheckStatus::Error, 'The recorded status sync runs could not be read; see the "polkurier" log channel.')];
        }
        if (null === $health->lastRun) {
            return [new CheckResult(self::ID, CheckStatus::Warning, 'No status sync run is recorded. Schedule "polkurier:shipments:sync-statuses" in cron, e.g. every 15 minutes.')];
        }
        $finished = $health->lastRun->finishedAt->format('Y-m-d H:i:s');
        if ($health->stale) {
            return [new CheckResult(self::ID, CheckStatus::Warning, sprintf('The last status sync run ended %s, more than %d hours ago; check that the cron entry runs.', $finished, StatusSyncHealthCheck::STALE_AFTER_SECONDS / 3600))];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf('The last status sync run ended %s.', $finished))];
    }
}
