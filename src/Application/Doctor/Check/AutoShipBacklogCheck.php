<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipPolicy;
use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Port\AutoShipBacklogReader;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Psr\Clock\ClockInterface;

/**
 * Checks that the channels' order state rules (ADR-0034) mark their shipments as shipped in time (audit PROD-18).
 *
 * A single failed ship does not change the exit code of polkurier:shipments:sync-statuses, so it is only a number here; a
 * shipment still waiting after StatusSyncHealthCheck::STALE_AFTER_SECONDS (a dozen runs of the cron) is a warning. The
 * warning ends without a fix once the event leaves the rule's window (AutoShipPolicy::MAX_EVENT_AGE_DAYS). Reports
 * counters and one date, never order data; an unreadable queue is an error row of RunDiagnostics, never zero.
 *
 * @internal
 */
final class AutoShipBacklogCheck implements DiagnosticCheck
{
    public const ID = 'auto_ship.backlog';

    public function __construct(
        private readonly AutoShipBacklogReader $backlog,
        private readonly ClockInterface $clock,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $backlog = $this->backlog->measure($this->clock->now(), StatusSyncHealthCheck::STALE_AFTER_SECONDS);
        if ($backlog->overdue > 0) {
            return [new CheckResult(self::ID, CheckStatus::Warning, sprintf(
                '%d shipments have waited more than %d hours to be marked as shipped by the order state rule (oldest since %s; %d of all due ones had an unsuccessful attempt). See the "polkurier" log channel and check that polkurier:shipments:sync-statuses runs and that the shop allows the "ship" transition. After %d days they are no longer marked automatically.',
                $backlog->overdue,
                StatusSyncHealthCheck::STALE_AFTER_SECONDS / 3600,
                $backlog->oldestEventAt?->format('Y-m-d H:i:s') ?? 'unknown',
                $backlog->attempted,
                AutoShipPolicy::MAX_EVENT_AGE_DAYS,
            ))];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf(
            '%d shipments are due to be marked as shipped; %d of them had an unsuccessful attempt.',
            $backlog->due,
            $backlog->attempted,
        ))];
    }
}
