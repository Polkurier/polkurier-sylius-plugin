<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentCancelled;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin action "acknowledge the cancellation reported by Polkurier" (R8 S7, ADR-0016 Q2).
 *
 * A status check (manual or automatic) that reads `A` on a created order only records the status, flags the order
 * as needing attention and stops the automatic checks; the plugin never drops an order on its own. This use case,
 * started by the admin from the order's status card, moves that order to history and returns the shipment to its
 * draft, through ShipmentCancellationStore::acknowledgeRemoteCancellation() — the same "cancelled" path as
 * CheckCancellation and ResolveCancellation — and clears our waybill from the Sylius tracking code
 * (CancelledOrderTracking). It makes no API call: `A` is final, so the stored read is enough. It takes the same
 * per-shipment lock as CreateShipment, CancelShipment and RefreshShipmentStatus and accepts only an active
 * `created` row with the posted external_order_id whose last read status is `A`. Logs (channel `polkurier`) carry
 * ids, the environment and the order number; never recipient data or API texts. The acknowledged cancellation is
 * announced as ShipmentCancelled (origin `remote`) through ShipmentEvents after the lock is released (ARCH-12).
 *
 * @internal
 */
final class AcknowledgeRemoteCancellation
{
    /**
     * @param ShipmentEvents $events receives ShipmentCancelled after an acknowledged cancellation (ARCH-12); no-op by default
     */
    public function __construct(
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentCancellationStore $cancellations,
        private readonly CancelledOrderTracking $tracking,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly ShipmentEvents $events = new NullShipmentEvents(),
    ) {
    }

    /**
     * Moves the remotely cancelled order to history, or explains why it did not; nothing is recorded on a refusal.
     *
     * A failure of the store's write other than a lost race propagates after a critical log line; the shipment then
     * stays `created` with the attention flag.
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $postedExternalOrderId external_order_id the admin saw on the page; must still be the row's
     * @param int|null $adminUserId           Sylius admin who acknowledged, recorded on the `resolve` row (D17)
     *
     * @return AcknowledgeRemoteCancellationReport refusal or none, the order number and the effect on the tracking code
     */
    public function __invoke(int $shipmentId, string $postedExternalOrderId, ?int $adminUserId): AcknowledgeRemoteCancellationReport
    {
        $correlationId = CorrelationId::generate();

        $lock = ShipmentLocks::operation($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(AcknowledgeRemoteCancellationRefusal::Busy, $shipmentId, $correlationId);
        }

        try {
            $report = $this->guardedAcknowledge($shipmentId, $postedExternalOrderId, $adminUserId, $correlationId);
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId, $shipmentId);
        }

        // Acknowledged only after the store moved the row with the posted external_order_id to history.
        if ($report->isAcknowledged() && null !== $report->environment) {
            $this->events->publish(new ShipmentCancelled(
                $shipmentId,
                $postedExternalOrderId,
                $report->orderNumber,
                $report->environment->value,
                $report->simulated,
                ShipmentCancelled::ORIGIN_REMOTE,
                $report->detached,
                $report->correlationId,
                $this->clock->now(),
            ));
        }

        return $report;
    }

    private function guardedAcknowledge(int $shipmentId, string $postedExternalOrderId, ?int $adminUserId, string $correlationId): AcknowledgeRemoteCancellationReport
    {
        $now = $this->clock->now();

        $record = $this->submissions->lookupOrder($shipmentId, $postedExternalOrderId);
        if (null === $record ||
            ShipmentRecord::STATE_CREATED !== $record->effectiveState($now) ||
            PolkurierOrderStatus::Cancelled !== $record->status->status()) {
            return $this->refused(AcknowledgeRemoteCancellationRefusal::NotRemotelyCancelled, $shipmentId, $correlationId);
        }

        try {
            $this->cancellations->acknowledgeRemoteCancellation(
                $shipmentId,
                $record->externalOrderId,
                new RemoteCancellationAcknowledgement($correlationId, $adminUserId, $now),
            );
        } catch (SubmissionConflictException) {
            return $this->refused(AcknowledgeRemoteCancellationRefusal::Conflict, $shipmentId, $correlationId, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier remote order cancellation could not be recorded.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'external_order_id' => $record->externalOrderId,
                'exception_class' => get_debug_type($exception),
            ]);

            throw $exception;
        }

        $tracking = $this->tracking->clear($record, $now, $correlationId);

        $this->logger->warning('Polkurier remote order cancellation acknowledged by the administrator.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record->externalOrderId,
            'environment' => $record->environment->value,
            'simulated' => $record->simulated,
            'order_number' => $record->orderNumber,
            'tracking' => $tracking?->value,
        ]);

        return new AcknowledgeRemoteCancellationReport($correlationId, null, $record->orderNumber, $tracking, $record->detached, $record->environment, $record->simulated);
    }

    private function refused(
        AcknowledgeRemoteCancellationRefusal $refusal,
        int $shipmentId,
        string $correlationId,
        ?ShipmentRecord $record = null,
    ): AcknowledgeRemoteCancellationReport {
        $this->logger->info('Polkurier remote order cancellation acknowledgement refused.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record?->externalOrderId,
            'refusal' => $refusal->value,
        ]);

        return new AcknowledgeRemoteCancellationReport($correlationId, $refusal, $record?->orderNumber);
    }
}
