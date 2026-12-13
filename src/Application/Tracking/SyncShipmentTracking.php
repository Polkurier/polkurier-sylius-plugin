<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case that copies the default waybill of a created Polkurier order into the tracking code of the
 * Sylius shipment (R6 S4, ADR-0013 F1-F13).
 *
 * Lives in the Application layer between the Sylius admin actions (create, reconcile, manual button) and the
 * ShipmentTrackingWriter port. It reads only the readable `created` row from ShipmentSubmissionStore, takes the
 * same per-shipment lock as CreateShipment, ReconcileShipment and ReleaseShipment, and never touches the
 * Polkurier order: a failed write changes nothing but the report. Mock orders are never written (F7).
 * A shipment with several live orders (ADR-0024 H10) keeps the number of its oldest live, non-simulated order with a
 * waybill in Sylius: a later order ends as Secondary without a write; nothing is promoted when the first is cancelled.
 * Logs (channel `polkurier`) carry ids, the outcome and the waybill; the tracking text already on the Sylius
 * shipment is free text typed by the merchant and is never logged.
 *
 * @internal
 */
final class SyncShipmentTracking
{
    public function __construct(
        private readonly ShipmentSubmissionStore $store,
        private readonly ShipmentTrackingWriter $writer,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Writes the waybill into the shipment's tracking code when the field is empty, or explains why not.
     *
     * Never throws: a store or writer failure becomes the Failed outcome and a critical log record, so callers
     * that run it after creating an order can still show the order result.
     *
     * @param int         $shipmentId      Sylius shipment id
     * @param string|null $externalOrderId order whose waybill is copied, read by the pair (shipment, order) so it may be
     *                                     a detached order (ADR-0024); null for the shipment's slot, as before
     *
     * @return TrackingSyncReport outcome, the waybill when the run got that far, and the correlation id
     */
    public function __invoke(int $shipmentId, ?string $externalOrderId = null): TrackingSyncReport
    {
        $correlationId = CorrelationId::generate();

        try {
            $lock = $this->lockFactory->createLock(CreateShipment::LOCK_PREFIX . $shipmentId, CreateShipment::LOCK_TTL_SECONDS);
            if (!$lock->acquire(false)) {
                return $this->report(TrackingSyncOutcome::Busy, $shipmentId, $correlationId);
            }

            try {
                return $this->guardedSync($shipmentId, $externalOrderId, $correlationId);
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            $this->logger->critical('Polkurier waybill could not be written to the Sylius shipment.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'outcome' => TrackingSyncOutcome::Failed->value,
                'exception' => $e::class,
            ]);

            return new TrackingSyncReport(TrackingSyncOutcome::Failed, $correlationId);
        }
    }

    private function guardedSync(int $shipmentId, ?string $externalOrderId, string $correlationId): TrackingSyncReport
    {
        $now = $this->clock->now();

        $record = null === $externalOrderId ? $this->store->find($shipmentId) : $this->store->lookupOrder($shipmentId, $externalOrderId);
        if (null === $record || ShipmentRecord::STATE_CREATED !== $record->effectiveState($now)) {
            return $this->report(TrackingSyncOutcome::NotCreated, $shipmentId, $correlationId);
        }
        if ($record->simulated) {
            return $this->report(TrackingSyncOutcome::Simulated, $shipmentId, $correlationId);
        }

        $waybill = $record->waybills[0] ?? '';
        if ('' === $waybill) {
            return $this->report(TrackingSyncOutcome::NoWaybill, $shipmentId, $correlationId);
        }

        if ($this->hasOlderTrackedOrder($record)) {
            return $this->report(TrackingSyncOutcome::Secondary, $shipmentId, $correlationId, $waybill);
        }

        $outcome = TrackingSyncOutcome::fromWrite($this->writer->writeIfEmpty($shipmentId, $waybill, $now));

        return $this->report($outcome, $shipmentId, $correlationId, $waybill);
    }

    /**
     * Whether an older live order of the same shipment owns the Sylius tracking number (H10): a non-simulated one with a
     * waybill. Detached orders are read oldest first and every one is older than the slot; one extra indexed query.
     */
    private function hasOlderTrackedOrder(ShipmentRecord $record): bool
    {
        foreach ($this->store->detachedOrdersOf($record->shipmentId)->orders as $order) {
            if ($order->externalOrderId === $record->externalOrderId) {
                return false;
            }
            if (!$order->simulated && '' !== ($order->waybills[0] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function report(TrackingSyncOutcome $outcome, int $shipmentId, string $correlationId, ?string $waybill = null): TrackingSyncReport
    {
        $context = ['correlation_id' => $correlationId, 'shipment_id' => $shipmentId, 'outcome' => $outcome->value];
        if (null !== $waybill) {
            $context['waybill'] = $waybill;
        }

        if ($outcome->needsAttention()) {
            $this->logger->warning('Polkurier waybill was not copied to the Sylius shipment.', $context);
        } else {
            $this->logger->info('Polkurier waybill sync finished.', $context);
        }

        return new TrackingSyncReport($outcome, $correlationId, $waybill);
    }
}
