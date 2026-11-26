<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin resolution of an unknown cancellation (R6b, ADR-0013 D4, G7, G11): the admin checked
 * the Polkurier panel and declares the order cancelled or still active.
 *
 * Lives in the Application layer between the Sylius admin POST action and ShipmentCancellationStore::resolve(). It
 * makes no API call. It takes the same per-shipment lock as CancelShipment and CheckCancellation, accepts only a
 * `cancel_unknown` row (or a stale `cancelling` one) with the posted external_order_id and requires the admin's
 * acknowledgement. A declared cancellation moves the order to history and clears our waybill from the Sylius
 * tracking code (CancelledOrderTracking). Logs (channel `polkurier`) carry ids, the order number and the choice;
 * never request data, recipient data or API texts.
 *
 * @internal
 */
final class ResolveCancellation
{
    public function __construct(
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentCancellationStore $cancellations,
        private readonly CancelledOrderTracking $tracking,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Records the admin's resolution of the unknown cancellation, or explains why it did not; nothing is recorded
     * on a refusal.
     *
     * A failure of the store's write other than a lost race propagates after a critical log line; the shipment
     * then stays `cancel_unknown`.
     *
     * @param int                $shipmentId            Sylius shipment id
     * @param string             $postedExternalOrderId external_order_id the admin saw, which must still be the row's
     * @param CancellationChoice $choice                what the admin declares after checking the Polkurier panel
     * @param bool               $acknowledged          the admin confirmed having checked the panel
     * @param int|null           $adminUserId           Sylius admin who resolved, recorded on the `resolve` row (D17)
     *
     * @return ResolveCancellationReport outcome or refusal, the order number and the effect on the tracking code
     */
    public function __invoke(int $shipmentId, string $postedExternalOrderId, CancellationChoice $choice, bool $acknowledged, ?int $adminUserId): ResolveCancellationReport
    {
        $correlationId = CorrelationId::generate();

        $lock = $this->lockFactory->createLock(CreateShipment::LOCK_PREFIX . $shipmentId, CreateShipment::LOCK_TTL_SECONDS);
        if (!$lock->acquire(false)) {
            return $this->refused(ResolveCancellationRefusal::Busy, $shipmentId, $correlationId);
        }

        try {
            return $this->guardedResolve($shipmentId, $postedExternalOrderId, $choice, $acknowledged, $adminUserId, $correlationId);
        } finally {
            $lock->release();
        }
    }

    private function guardedResolve(
        int $shipmentId,
        string $postedExternalOrderId,
        CancellationChoice $choice,
        bool $acknowledged,
        ?int $adminUserId,
        string $correlationId,
    ): ResolveCancellationReport {
        $now = $this->clock->now();

        $record = $this->submissions->lookup($shipmentId)->record;
        if (null === $record ||
            ShipmentRecord::STATE_CANCEL_UNKNOWN !== $record->effectiveState($now) ||
            !hash_equals($record->externalOrderId, $postedExternalOrderId)) {
            return $this->refused(ResolveCancellationRefusal::NotCancelUnknown, $shipmentId, $correlationId);
        }
        if (!$acknowledged) {
            return $this->refused(ResolveCancellationRefusal::NotAcknowledged, $shipmentId, $correlationId, $record);
        }

        try {
            $this->cancellations->resolve($shipmentId, $record->externalOrderId, new CancellationResolution($choice, $correlationId, $adminUserId, $now));
        } catch (SubmissionConflictException) {
            return $this->refused(ResolveCancellationRefusal::Conflict, $shipmentId, $correlationId, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier order cancellation resolution could not be recorded.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'external_order_id' => $record->externalOrderId,
                'choice' => $choice->value,
                'exception' => get_debug_type($exception),
            ]);

            throw $exception;
        }

        $outcome = CancellationChoice::Cancelled === $choice ? ResolveCancellationOutcome::Cancelled : ResolveCancellationOutcome::StillActive;
        $tracking = ResolveCancellationOutcome::Cancelled === $outcome ? $this->tracking->clear($record, $now, $correlationId) : null;

        $this->logger->warning('Polkurier order cancellation resolved by the administrator.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record->externalOrderId,
            'outcome' => $outcome->value,
            'environment' => $record->environment->value,
            'order_number' => $record->orderNumber,
            'tracking' => $tracking?->value,
        ]);

        return new ResolveCancellationReport($outcome, $correlationId, null, $record->orderNumber, $tracking);
    }

    private function refused(ResolveCancellationRefusal $refusal, int $shipmentId, string $correlationId, ?ShipmentRecord $record = null): ResolveCancellationReport
    {
        $this->logger->info('Polkurier order cancellation resolution refused.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record?->externalOrderId,
            'outcome' => ResolveCancellationOutcome::Refused->value,
            'refusal' => $refusal->value,
        ]);

        return ResolveCancellationReport::refused($refusal, $correlationId, $record?->orderNumber);
    }
}
