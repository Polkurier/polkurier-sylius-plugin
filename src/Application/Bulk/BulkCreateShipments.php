<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentConfirmation;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentOutcome;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentRefusal;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentReport;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the "send selected" button of the bulk shipping page (ADR-0028 variant A, K4, K10, K12, K21).
 *
 * Lives in the Application layer between the Sylius admin bulk POST action and the unchanged CreateShipment use case,
 * which it calls once per row, one row after another, with the row's own confirmation (fingerprint and account target
 * key) and no acknowledgement at all (K7): every guard of the single flow applies to every row. A global
 * non-blocking lock lets only one run go at a time; a shipment listed twice is sent once; after the time budget no
 * further row is started (but at least one always is); the row in flight may still run two API calls (pickup window
 * check and create_order), so the request lasts up to the budget plus two calls' timeouts. BulkRunPolicy decides after each row whether the run goes on,
 * benches the row's channel (or its cash on delivery rows, or its rows of one carrier service) or stops. Each created and recorded order gets its waybill
 * copied into Sylius by SyncShipmentTracking, as in the single flow; a failure there never changes the row.
 * Logs (channel `polkurier`) carry ids, outcome codes and correlation ids only, never request or recipient data.
 *
 * @internal
 */
final class BulkCreateShipments
{
    public const LOCK_NAME = 'polkurier_bulk_create_run';

    /**
     * Added to the time budget for the lock's TTL: the row in flight at the end of the budget may still run two
     * guarded calls (pickup check and create_order), each covered by ShipmentLocks::OPERATION_TTL_SECONDS.
     */
    public const LOCK_MARGIN_SECONDS = 2 * ShipmentLocks::OPERATION_TTL_SECONDS;

    /**
     * @param int $timeBudgetSeconds `polkurier_sylius.bulk.time_budget`: seconds after which no further row is started
     */
    public function __construct(
        private readonly CreateShipment $createShipment,
        private readonly SyncShipmentTracking $syncTracking,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly int $timeBudgetSeconds,
    ) {
    }

    /**
     * Creates the Polkurier orders of the given shipments one after another, or explains per row why not.
     *
     * Never throws for a row: a draft that cannot be built skips the row, and an unexpected failure of CreateShipment
     * stops the run with the rows done so far reported. That row is reported as uncertain (Unknown, without a report):
     * the exception does not tell whether create_order was sent, so the order may exist and the admin must check it in
     * Polkurier.
     *
     * @param iterable<BulkCreateItem> $items       ticked rows in page order; drafts are built lazily, per started row
     * @param int|null                 $adminUserId Sylius admin who confirmed, recorded with every attempt
     *
     * @return BulkCreateReport one row per distinct shipment in input order, the stop reason and the run's correlation id
     */
    public function __invoke(iterable $items, ?int $adminUserId): BulkCreateReport
    {
        $runId = CorrelationId::generate();
        $lock = $this->lockFactory->createLock(self::LOCK_NAME, $this->timeBudgetSeconds + self::LOCK_MARGIN_SECONDS, autoRelease: false);
        if (!$lock->acquire(false)) {
            $rows = [];
            foreach ($this->distinct($items) as $item) {
                $rows[] = new BulkCreateRow($item->shipmentId, BulkRowOutcome::NotStarted);
            }
            $this->logger->info('Polkurier bulk run refused: another run is in progress.', ['run_correlation_id' => $runId, 'rows' => \count($rows)]);

            return new BulkCreateReport($rows, BulkStop::AlreadyRunning, $runId);
        }

        try {
            $report = $this->run($items, $adminUserId, $runId);
        } finally {
            LockRelease::quietly($lock, $this->logger, $runId);
        }

        $this->logger->info('Polkurier bulk run finished.', ['run_correlation_id' => $runId, 'stop' => $report->stop?->value] + $report->counts());

        return $report;
    }

    /**
     * @param iterable<BulkCreateItem> $items
     */
    private function run(iterable $items, ?int $adminUserId, string $runId): BulkCreateReport
    {
        $startedAt = $this->clock->now();
        $started = 0;
        $stop = null;
        /** @var array<string, true> $benchedChannels */
        $benchedChannels = [];
        /** @var array<string, true> $benchedCod */
        $benchedCod = [];
        /** @var array<string, true> $benchedServices keyed by channel code and service code */
        $benchedServices = [];
        $rows = [];

        foreach ($this->distinct($items) as $item) {
            if (null !== $stop) {
                $rows[] = new BulkCreateRow($item->shipmentId, BulkRowOutcome::NotStarted);

                continue;
            }
            if (isset($benchedChannels[$item->channelCode])) {
                $rows[] = $this->notSent($item, BulkRowOutcome::ChannelBenched, $runId);

                continue;
            }
            if ($item->cashOnDelivery && isset($benchedCod[$item->channelCode])) {
                $rows[] = $this->notSent($item, BulkRowOutcome::CodBenched, $runId);

                continue;
            }
            if ('' !== $item->serviceCode && isset($benchedServices[self::serviceKey($item)])) {
                $rows[] = $this->notSent($item, BulkRowOutcome::ServiceBenched, $runId);

                continue;
            }
            if ($started > 0 && $this->secondsSince($startedAt) >= $this->timeBudgetSeconds) {
                $stop = BulkStop::TimeBudget;
                $rows[] = new BulkCreateRow($item->shipmentId, BulkRowOutcome::NotStarted);

                continue;
            }

            ++$started;
            [$row, $decision, $rowStop] = $this->start($item, $adminUserId, $runId);
            $rows[] = $row;

            if (BulkRunPolicy::StopRun === $decision) {
                $stop = $rowStop;
            } elseif (BulkRunPolicy::BenchChannel === $decision) {
                $benchedChannels[$item->channelCode] = true;
            } elseif (BulkRunPolicy::BenchCodInChannel === $decision) {
                $benchedCod[$item->channelCode] = true;
            } elseif (BulkRunPolicy::BenchServiceInChannel === $decision && '' !== $item->serviceCode) {
                $benchedServices[self::serviceKey($item)] = true;
            }
        }

        return new BulkCreateReport($rows, $stop, $runId);
    }

    /**
     * Sends one row and classifies its outcome.
     *
     * @return array{BulkCreateRow, BulkRunPolicy, BulkStop}
     */
    private function start(BulkCreateItem $item, ?int $adminUserId, string $runId): array
    {
        try {
            $draft = ($item->draft)();
            if ($draft->shipmentId !== $item->shipmentId) {
                throw new \UnexpectedValueException('The draft factory returned no draft of the row\'s shipment.');
            }
        } catch (\Throwable $exception) {
            // Class only: a draft builder's message may quote order or address data.
            $this->logger->warning('Polkurier bulk row skipped: the draft could not be built.', [
                'run_correlation_id' => $runId,
                'shipment_id' => $item->shipmentId,
                'channel' => $item->channelCode,
                'exception_class' => get_debug_type($exception),
            ]);

            return [new BulkCreateRow($item->shipmentId, BulkRowOutcome::Skipped), BulkRunPolicy::Continue, BulkStop::Unknown];
        }

        // K7: bulk never acknowledges anything; rows needing an acknowledgement are refused by CreateShipment.
        $confirmation = new CreateShipmentConfirmation($item->fingerprint, $item->target, shippedAcknowledged: false, noCodAcknowledged: false, additionalOrdersKey: '');

        try {
            $report = ($this->createShipment)($draft, $item->channelCode, $confirmation, $adminUserId);
        } catch (\Throwable $exception) {
            // The failure may predate the send (e.g. a failed claim write) or follow it, so the order may exist: the row is
            // uncertain, without a report (ADR-0028).
            $this->logger->critical('Polkurier bulk run stopped: CreateShipment failed unexpectedly, the row\'s order may exist.', [
                'run_correlation_id' => $runId,
                'shipment_id' => $item->shipmentId,
                'channel' => $item->channelCode,
                'exception_class' => get_debug_type($exception),
            ]);

            return [new BulkCreateRow($item->shipmentId, BulkRowOutcome::Unknown), BulkRunPolicy::StopRun, BulkStop::Unknown];
        }

        $decision = BulkRunPolicy::classify($report);
        $outcome = match ($report->outcome) {
            CreateShipmentOutcome::Created => BulkRowOutcome::Created,
            CreateShipmentOutcome::Unknown => BulkRowOutcome::Unknown,
            default => BulkRowOutcome::Skipped,
        };
        $stop = match (true) {
            CreateShipmentOutcome::Unknown === $report->outcome => BulkStop::Unknown,
            CreateShipmentRefusal::Disabled === $report->refusal => BulkStop::Disabled,
            default => BulkStop::HostFailure,
        };

        // K21: the waybill goes into Sylius only after the record is safely `created`, as in the single flow.
        $tracking = null;
        if (CreateShipmentOutcome::Created === $report->outcome && !$report->unsaved) {
            try {
                $tracking = ($this->syncTracking)($item->shipmentId);
            } catch (\Throwable $exception) {
                $this->logger->error('Polkurier bulk row: the waybill could not be copied to Sylius.', [
                    'run_correlation_id' => $runId,
                    'shipment_id' => $item->shipmentId,
                    'correlation_id' => $report->correlationId,
                    'exception_class' => get_debug_type($exception),
                ]);
            }
        }

        $this->logRow($item, $outcome, $runId, $report, $decision);

        return [new BulkCreateRow($item->shipmentId, $outcome, $report, $tracking), $decision, $stop];
    }

    private static function serviceKey(BulkCreateItem $item): string
    {
        return $item->channelCode . "\0" . $item->serviceCode;
    }

    private function notSent(BulkCreateItem $item, BulkRowOutcome $outcome, string $runId): BulkCreateRow
    {
        $this->logRow($item, $outcome, $runId);

        return new BulkCreateRow($item->shipmentId, $outcome);
    }

    private function logRow(BulkCreateItem $item, BulkRowOutcome $outcome, string $runId, ?CreateShipmentReport $report = null, ?BulkRunPolicy $decision = null): void
    {
        $this->logger->info('Polkurier bulk row finished.', [
            'run_correlation_id' => $runId,
            'shipment_id' => $item->shipmentId,
            'channel' => $item->channelCode,
            'outcome' => $outcome->value,
            'correlation_id' => $report?->correlationId,
            'create_outcome' => $report?->outcome->value,
            'refusal' => $report?->refusal?->value,
            'category' => $report?->failure?->category->value,
            'api_error_code' => $report?->failure?->apiErrorCode,
            'decision' => $decision?->name,
        ]);
    }

    /**
     * Yields each shipment once, in input order (invariant 3: no row is sent twice in one run).
     *
     * @param iterable<BulkCreateItem> $items
     *
     * @return \Generator<int, BulkCreateItem>
     */
    private function distinct(iterable $items): \Generator
    {
        $seen = [];
        foreach ($items as $item) {
            if (isset($seen[$item->shipmentId])) {
                continue;
            }
            $seen[$item->shipmentId] = true;

            yield $item;
        }
    }

    private function secondsSince(\DateTimeImmutable $start): float
    {
        return (float) $this->clock->now()->format('U.u') - (float) $start->format('U.u');
    }
}
