<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Tells the admin whether the cron of the automatic status checks runs (R8 S6, ADR-0016 telemetry).
 *
 * Application-layer query behind the "last automatic run" line of the status card: one read of the newest recorded
 * run (StatusSyncRunStore). The cron is expected every 15 minutes, so a run older than STALE_AFTER_SECONDS (or none)
 * while the checks are enabled is reported as stale. A failed read is logged and reported as unreadable (not as stale:
 * nothing is known about the cron), never thrown, so the shipment page always renders.
 *
 * @internal
 */
final class StatusSyncHealthCheck
{
    /** No finished run for this long (the cron runs every 15 minutes) means the checks are not running. */
    public const STALE_AFTER_SECONDS = 3 * 3600;

    public function __construct(
        private readonly StatusSyncRunStore $runs,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $enabled,
    ) {
    }

    /**
     * Reads the newest run of one transport and judges whether it is recent enough.
     *
     * @param bool $simulated true for the runs of the mock transport (simulated orders), false for the real API
     *
     * @return StatusSyncHealth the newest run and whether the checks look stale
     */
    public function check(bool $simulated): StatusSyncHealth
    {
        if (!$this->enabled) {
            return new StatusSyncHealth(false, null, false);
        }

        try {
            $lastRun = $this->runs->lastRun($simulated);
        } catch (\Throwable $exception) {
            $this->logger->warning('Polkurier status sync runs could not be read.', ['exception_class' => get_debug_type($exception)]);

            return new StatusSyncHealth(true, null, false, unreadable: true);
        }

        $stale = null === $lastRun ||
            $this->clock->now()->getTimestamp() - $lastRun->finishedAt->getTimestamp() > self::STALE_AFTER_SECONDS;

        return new StatusSyncHealth(true, $lastRun, $stale);
    }
}
