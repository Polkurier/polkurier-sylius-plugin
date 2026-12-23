<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\AutoShip;

/**
 * Outcome of one cron run of the automatic "ship" (ADR-0034 M8, M9), printed by `polkurier:shipments:sync-statuses`.
 *
 * Counters only: no order numbers and no addresses, so the command output and the log stay free of personal data.
 *
 * @internal
 */
final class AutoShipRunReport
{
    /**
     * @param AutoShipStop $stop          why the run ended
     * @param string       $correlationId correlation id of the run's log lines
     * @param int          $due           due shipments found (with --dry-run: all of them, otherwise at most the batch)
     * @param int          $shipped       shipments marked as shipped
     * @param int          $refused       shipments Sylius refused to ship (changed meanwhile)
     * @param int          $busy          shipments skipped because another operation held their lock
     * @param int          $failed        ships that failed
     * @param int          $emailFailed   shipments shipped whose confirmation e-mail failed
     */
    public function __construct(
        public readonly AutoShipStop $stop,
        public readonly string $correlationId,
        public readonly int $due = 0,
        public readonly int $shipped = 0,
        public readonly int $refused = 0,
        public readonly int $busy = 0,
        public readonly int $failed = 0,
        public readonly int $emailFailed = 0,
    ) {
    }

    /**
     * Whether a brake cut the run short: the due shipments could not be read, the shipper became unusable or too many
     * ships failed in a row. Such a run left shipments unshipped for a reason a cron monitor should see; single failed
     * ships and the ordinary batch and time limits do not count.
     */
    public function isDegraded(): bool
    {
        return \in_array($this->stop, [AutoShipStop::StoreFailure, AutoShipStop::ShipperUnusable, AutoShipStop::ConsecutiveFailures], true);
    }
}
