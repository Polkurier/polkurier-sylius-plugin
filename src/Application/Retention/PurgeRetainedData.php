<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Retention;

use Polkurier\SyliusPlugin\Application\Port\RetentionStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Use case of the data retention run (R10 S6, ADR-0019 D7, audit DB-01).
 *
 * Started by the console command `polkurier:retention:purge` from cron; nothing is purged without it. Computes the
 * cutoff from the clock and the retention period, then either counts what would change (dry run) or anonymises the
 * expired shipment rows and deletes the expired read attempts through RetentionStore, batch by batch with a short pause after every full batch. Which rows
 * qualify and which are never touched is defined by RetentionStore. A failing step stops the run; the batches committed
 * before it stay and are reported. Logs counts only, on the "polkurier" channel.
 *
 * @internal
 */
final class PurgeRetainedData
{
    public const DEFAULT_DAYS = 90;

    /** Lower bound of the period: shorter would purge data of orders the admin may still be working on. */
    public const MIN_DAYS = 30;

    /** Upper bound, so a typo cannot overflow the date arithmetic. */
    public const MAX_DAYS = 3650;

    public const DEFAULT_BATCH_SIZE = 500;

    /** Pause in seconds after every full batch, so a large backlog does not keep the database busy (audit PERF-13). */
    public const BATCH_PAUSE_SECONDS = 0.05;

    /**
     * @param int $batchSize rows per batch (and per transaction), at least 1
     *
     * @throws \InvalidArgumentException when $batchSize is below 1
     */
    public function __construct(
        private readonly RetentionStore $store,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly int $batchSize = self::DEFAULT_BATCH_SIZE,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The retention batch size must be at least 1.');
        }
    }

    /**
     * Runs the retention once.
     *
     * @param int  $days   retention period in days, MIN_DAYS to MAX_DAYS
     * @param bool $dryRun true to count only, without any write
     *
     * @return RetentionReport the counts; `failed` when a batch could not be written
     *
     * @throws \InvalidArgumentException when $days is outside MIN_DAYS..MAX_DAYS
     */
    public function __invoke(int $days = self::DEFAULT_DAYS, bool $dryRun = false): RetentionReport
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException(sprintf('The retention period must be from %d to %d days.', self::MIN_DAYS, self::MAX_DAYS));
        }

        $cutoff = $this->clock->now()->modify(sprintf('-%d days', $days));
        $shipments = 0;
        $attempts = 0;

        try {
            if ($dryRun) {
                $shipments = $this->store->countExpiredShipments($cutoff);
                $attempts = $this->store->countExpiredReadAttempts($cutoff);
            } else {
                $this->drain(fn (int $after): RetentionBatch => $this->store->anonymiseShipments($cutoff, $after, $this->batchSize), $shipments);
                $this->drain(fn (int $after): RetentionBatch => $this->store->deleteReadAttempts($cutoff, $after, $this->batchSize), $attempts);
            }
        } catch (\Throwable $exception) {
            $this->logger->critical('Polkurier retention run stopped: the database refused a step.', [
                'days' => $days,
                'dry_run' => $dryRun,
                'shipments' => $shipments,
                'attempts' => $attempts,
                'exception_class' => $exception::class,
            ]);

            return new RetentionReport($days, $cutoff, $dryRun, $shipments, $attempts, true);
        }

        $report = new RetentionReport($days, $cutoff, $dryRun, $shipments, $attempts);
        $this->log($report);

        return $report;
    }

    /**
     * Runs batches until one comes back short, adding what each changed to $changed as it commits, so a failure
     * still leaves the count of the committed batches.
     *
     * @param \Closure(int): RetentionBatch $batch   one batch after the given id
     * @param int                           $changed rows changed so far, increased per batch
     */
    private function drain(\Closure $batch, int &$changed): void
    {
        $after = 0;
        do {
            $result = $batch($after);
            $changed += $result->changed;
            $after = $result->lastId;
            $full = $result->selected >= $this->batchSize;
            if ($full) {
                $this->clock->sleep(self::BATCH_PAUSE_SECONDS);
            }
        } while ($full);
    }

    private function log(RetentionReport $report): void
    {
        $this->logger->info('Polkurier retention run finished.', [
            'days' => $report->days,
            'dry_run' => $report->dryRun,
            'shipments' => $report->shipments,
            'attempts' => $report->attempts,
        ]);
    }
}
