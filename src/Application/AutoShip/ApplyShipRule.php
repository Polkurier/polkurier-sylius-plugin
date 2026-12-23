<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\AutoShip;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\AutoShipStore;
use Polkurier\SyliusPlugin\Application\Port\Exception\ShipperUnusable;
use Polkurier\SyliusPlugin\Application\Port\Result\DueAutoShip;
use Polkurier\SyliusPlugin\Application\Port\SyliusShipmentShipper;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Applies the channel's order state rule: marks Sylius shipments as shipped (ADR-0034).
 *
 * Application-layer use case with two entry points (M7):
 *  - forShipment(): right after an admin action on one shipment (create, reconcile, manual status refresh), outside the
 *    lock and the transaction of that action, the way SyncShipmentTracking runs;
 *  - __invoke(): the phase of `polkurier:shipments:sync-statuses` after the status pass, which covers bulk shipping,
 *    status changes seen by the cron and the retries; one run at a time (a non-blocking lock in the shared lock store),
 *    at most AutoShipPolicy::BATCH_LIMIT shipments, never attempted first, then least recently attempted, each oldest
 *    event first, within AutoShipPolicy::TIME_LIMIT_SECONDS.
 *
 * For each shipment it takes the per-shipment operation lock without waiting (a busy shipment waits for a later run),
 * re-checks under the lock that the shipment is still due (AutoShipStore::dueFor) and asks the SyliusShipmentShipper to
 * apply `ship`. Sylius refusing the transition (shipped or cancelled meanwhile, by hand or otherwise) ends as Refused:
 * the plugin never overrides a person (invariant 3). The confirmation e-mail goes out only after a successful ship and
 * only when the channel asks for it (M3); its failure never undoes the ship. An attempt that ends as Failed or Refused,
 * or with an unusable shipper, is remembered (AutoShipStore::markAttempted), so that such shipments cannot block the
 * newer ones; Busy, NotDue, Shipped and a dry run are not. Never throws; the store and the shipper are
 * the only collaborators that touch the database. Logs (channel `polkurier`) carry ids, the channel and the outcome; never
 * customer data.
 *
 * @internal
 */
final class ApplyShipRule
{
    /** Name of the lock that keeps cron runs from overlapping, in the shared lock store. */
    public const LOCK_NAME = 'polkurier_auto_ship_run';

    /** The run lock outlives the time limit by this much, to cover the last ship. */
    public const LOCK_MARGIN_SECONDS = 300;

    public function __construct(
        private readonly AutoShipStore $store,
        private readonly SyliusShipmentShipper $shipper,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Applies the rule to one Sylius shipment when it is due now.
     *
     * Never throws: any failure becomes the Failed outcome and a log record, so the admin action that called it can still
     * show its own result.
     *
     * @param int $shipmentId id of the Sylius shipment
     *
     * @return AutoShipReport outcome, whether the e-mail went out, and the correlation id
     */
    public function forShipment(int $shipmentId): AutoShipReport
    {
        $correlationId = CorrelationId::generate();

        try {
            // Cheap check first: a channel without a rule never takes the lock.
            if (null === $this->store->dueFor($shipmentId, $this->clock->now())) {
                return new AutoShipReport(AutoShipOutcome::NotDue, $correlationId);
            }

            [$outcome, $emailSent] = $this->shipLocked($shipmentId, $correlationId);
            if (AutoShipOutcome::Refused === $outcome) {
                $this->markAttempted($shipmentId, $correlationId);
            }

            return new AutoShipReport($outcome, $correlationId, $emailSent);
        } catch (\Throwable $exception) {
            $this->logFailure($shipmentId, $correlationId, $exception);
            $this->markAttempted($shipmentId, $correlationId);

            return new AutoShipReport(AutoShipOutcome::Failed, $correlationId);
        }
    }

    /**
     * Applies the rule to the due shipments once, within the limits, and reports what happened.
     *
     * @param string|null $channelCode only orders of this Sylius channel; null = every channel
     * @param bool        $dryRun      only count the due shipments: no lock, no ship, no e-mail
     *
     * @return AutoShipRunReport why the run ended and its counters
     */
    public function __invoke(?string $channelCode = null, bool $dryRun = false): AutoShipRunReport
    {
        $correlationId = CorrelationId::generate();

        if ($dryRun) {
            try {
                return new AutoShipRunReport(AutoShipStop::DryRun, $correlationId, $this->store->countDue($this->clock->now(), $channelCode));
            } catch (\Throwable $exception) {
                $this->logStoreFailure($correlationId, $exception);

                return new AutoShipRunReport(AutoShipStop::StoreFailure, $correlationId);
            }
        }

        $lock = $this->lockFactory->createLock(self::LOCK_NAME, AutoShipPolicy::TIME_LIMIT_SECONDS + self::LOCK_MARGIN_SECONDS, autoRelease: false);

        try {
            if (!$lock->acquire(false)) {
                $this->logger->info('Polkurier automatic ship run skipped: another run is in progress.', ['correlation_id' => $correlationId]);

                return new AutoShipRunReport(AutoShipStop::AlreadyRunning, $correlationId);
            }
        } catch (\Throwable $exception) {
            $this->logger->critical('Polkurier automatic ship run stopped: the lock store is unavailable.', [
                'correlation_id' => $correlationId,
                'exception_class' => get_debug_type($exception),
            ]);

            return new AutoShipRunReport(AutoShipStop::StoreFailure, $correlationId);
        }

        try {
            return $this->run($correlationId, $channelCode);
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId);
        }
    }

    private function run(string $correlationId, ?string $channelCode): AutoShipRunReport
    {
        $startedAt = $this->clock->now();
        $shipped = $refused = $busy = $failed = $emailFailed = $consecutive = $handled = 0;
        $stop = AutoShipStop::Finished;

        try {
            $due = $this->store->due($startedAt, AutoShipPolicy::BATCH_LIMIT, $channelCode);
        } catch (\Throwable $exception) {
            $this->logStoreFailure($correlationId, $exception);

            return $this->finish(new AutoShipRunReport(AutoShipStop::StoreFailure, $correlationId));
        }

        foreach ($due as $entry) {
            if ($this->elapsedSeconds($startedAt) >= AutoShipPolicy::TIME_LIMIT_SECONDS) {
                $stop = AutoShipStop::TimeLimit;

                break;
            }

            try {
                [$outcome, , $emailFailedNow] = $this->shipLocked($entry->shipmentId, $correlationId);
            } catch (ShipperUnusable $exception) {
                ++$failed;
                $this->logFailure($entry->shipmentId, $correlationId, $exception);
                $this->markAttempted($entry->shipmentId, $correlationId);
                $stop = AutoShipStop::ShipperUnusable;

                break;
            } catch (\Throwable $exception) {
                $outcome = AutoShipOutcome::Failed;
                $emailFailedNow = false;
                $this->logFailure($entry->shipmentId, $correlationId, $exception);
            }

            if (AutoShipOutcome::Failed === $outcome || AutoShipOutcome::Refused === $outcome) {
                $this->markAttempted($entry->shipmentId, $correlationId);
            }

            ++$handled;
            $consecutive = AutoShipOutcome::Failed === $outcome ? $consecutive + 1 : 0;
            match ($outcome) {
                AutoShipOutcome::Shipped => ++$shipped,
                AutoShipOutcome::Refused => ++$refused,
                AutoShipOutcome::Busy => ++$busy,
                AutoShipOutcome::Failed => ++$failed,
                AutoShipOutcome::NotDue => null,
            };
            if ($emailFailedNow) {
                ++$emailFailed;
            }
            if ($consecutive >= AutoShipPolicy::MAX_CONSECUTIVE_FAILURES) {
                $stop = AutoShipStop::ConsecutiveFailures;

                break;
            }
        }

        if (AutoShipStop::Finished === $stop && AutoShipPolicy::BATCH_LIMIT === \count($due) && $handled === \count($due)) {
            $stop = AutoShipStop::BatchLimit;
        }

        return $this->finish(new AutoShipRunReport($stop, $correlationId, \count($due), $shipped, $refused, $busy, $failed, $emailFailed));
    }

    /**
     * Ships one shipment under its operation lock, after re-checking that it is still due.
     *
     * @return array{AutoShipOutcome, bool, bool} the outcome, whether the e-mail went out, whether the e-mail failed
     *
     * @throws ShipperUnusable when the shipper can no longer work in this process
     * @throws \Throwable      when the store, the transition or a listener failed
     */
    private function shipLocked(int $shipmentId, string $correlationId): array
    {
        $lock = ShipmentLocks::operation($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            $this->log(AutoShipOutcome::Busy, $shipmentId, $correlationId, null);

            return [AutoShipOutcome::Busy, false, false];
        }

        try {
            $entry = $this->store->dueFor($shipmentId, $this->clock->now());
            if (null === $entry) {
                $this->log(AutoShipOutcome::NotDue, $shipmentId, $correlationId, null);

                return [AutoShipOutcome::NotDue, false, false];
            }

            if (!$this->shipper->ship($shipmentId)) {
                $this->log(AutoShipOutcome::Refused, $shipmentId, $correlationId, $entry);

                return [AutoShipOutcome::Refused, false, false];
            }
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId, $shipmentId);
        }

        $this->log(AutoShipOutcome::Shipped, $shipmentId, $correlationId, $entry);
        if (!$entry->sendEmail) {
            return [AutoShipOutcome::Shipped, false, false];
        }

        try {
            $this->shipper->sendShippedEmail($shipmentId);

            return [AutoShipOutcome::Shipped, true, false];
        } catch (\Throwable $exception) {
            $this->logger->warning('Polkurier automatic ship: the Sylius shipment e-mail failed.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'exception_class' => get_debug_type($exception),
            ]);

            return [AutoShipOutcome::Shipped, false, true];
        }
    }

    /** The marker only orders later runs, so a failed write is logged and never changes this attempt's result. */
    private function markAttempted(int $shipmentId, string $correlationId): void
    {
        try {
            $this->store->markAttempted($shipmentId, $this->clock->now());
        } catch (\Throwable $exception) {
            $this->logger->warning('Polkurier automatic ship: the attempt could not be remembered.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'exception_class' => get_debug_type($exception),
            ]);
        }
    }

    private function finish(AutoShipRunReport $report): AutoShipRunReport
    {
        $this->logger->info('Polkurier automatic ship run finished.', [
            'correlation_id' => $report->correlationId,
            'stop' => $report->stop->value,
            'due' => $report->due,
            'shipped' => $report->shipped,
            'refused' => $report->refused,
            'busy' => $report->busy,
            'failed' => $report->failed,
            'email_failed' => $report->emailFailed,
        ]);

        return $report;
    }

    private function log(AutoShipOutcome $outcome, int $shipmentId, string $correlationId, ?DueAutoShip $entry): void
    {
        $this->logger->info('Polkurier automatic ship: ' . $outcome->value . '.', array_filter([
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'outcome' => $outcome->value,
            'external_order_id' => $entry?->externalOrderId,
            'channel_code' => $entry?->channelCode,
        ], static fn (mixed $value): bool => null !== $value));
    }

    private function logFailure(int $shipmentId, string $correlationId, \Throwable $exception): void
    {
        $this->logger->error('Polkurier automatic ship failed.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'outcome' => AutoShipOutcome::Failed->value,
            'exception_class' => get_debug_type($exception),
        ]);
    }

    private function logStoreFailure(string $correlationId, \Throwable $exception): void
    {
        $this->logger->critical('Polkurier automatic ship run stopped: the due shipments could not be read.', [
            'correlation_id' => $correlationId,
            'exception_class' => get_debug_type($exception),
        ]);
    }

    private function elapsedSeconds(\DateTimeImmutable $startedAt): float
    {
        return (float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u');
    }
}
