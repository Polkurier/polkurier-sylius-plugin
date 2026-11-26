<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Retention;

/**
 * Summary of one retention run (R10 S6), for the console command and the run's log line.
 *
 * Counts, the cutoff and the mode only: no ids, order data or recipient details.
 *
 * @internal
 */
final class RetentionReport
{
    /**
     * @param int                $days       retention period the run used
     * @param \DateTimeImmutable $cutoff     rows that reached a final state (or attempts started) before it qualify
     * @param bool               $dryRun     whether the counts are only a preview and nothing was written
     * @param int                $shipments  shipment rows anonymised (or that would be, on a dry run)
     * @param int                $attempts   read attempts deleted (or that would be, on a dry run)
     * @param bool               $failed     whether a step failed; the counts then cover only the batches committed before it
     */
    public function __construct(
        public readonly int $days,
        public readonly \DateTimeImmutable $cutoff,
        public readonly bool $dryRun,
        public readonly int $shipments = 0,
        public readonly int $attempts = 0,
        public readonly bool $failed = false,
    ) {
    }
}
