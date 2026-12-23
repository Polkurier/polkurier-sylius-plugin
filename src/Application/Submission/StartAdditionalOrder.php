<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentDetached;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEligibilityReader;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\NullShipmentEvents;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin action "additional parcel" (ADR-0024, variant A): the first of the two explicit steps of
 * an additional Polkurier order for a shipment whose slot holds a created order.
 *
 * Lives in the Application layer between the Sylius admin POST action (ADR-0024 S3) and ShipmentSubmissionStore. Under
 * the same non-blocking per-shipment lock as CreateShipment and the cancellation use cases it re-reads the slot and
 * accepts only an effectively `created` order with the posted external_order_id (H2) whose last read status is not `A`
 * (H3), the admin's confirmation and Sylius states that still allow a Polkurier order (ShipmentEligibilityReader,
 * ADR-0014 D1). Then ShipmentSubmissionStore::detach() moves the order to its own inactive row and returns the slot to
 * a draft keeping the H5 edits, with a `detach` audit row (H13). The order itself stays live in Polkurier: its label,
 * status and cancellation work on its own row. No API is called; the second step, creating the additional order, is
 * CreateShipment with a confirmation bound to the live orders (AdditionalOrdersKey). There is no limit on the number of
 * live orders per shipment (H4). Logs (channel `polkurier`) carry ids, codes and the order number only. The detach is
 * announced as ShipmentDetached through ShipmentEvents after the lock is released (ARCH-12).
 *
 * @internal
 */
final class StartAdditionalOrder
{
    /**
     * @param bool           $enabled `polkurier_sylius.order_submission.enabled` (H14): without it no additional order can be created
     * @param ShipmentEvents $events  receives ShipmentDetached after a recorded detach (ARCH-12); no-op by default
     */
    public function __construct(
        private readonly ShipmentSubmissionStore $store,
        private readonly ShipmentEligibilityReader $eligibility,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $enabled,
        private readonly ShipmentEvents $events = new NullShipmentEvents(),
    ) {
    }

    /**
     * Detaches the shipment's created order so a draft for an additional order opens, or explains why it did not;
     * nothing is recorded on a refusal.
     *
     * A failure of the store's write other than a lost race propagates after a critical log line; the transaction was
     * rolled back, so the shipment is unchanged.
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $postedExternalOrderId external_order_id of the order the admin saw on the confirmation page
     * @param bool     $confirmed             the admin ticked the confirmation
     * @param int|null $adminUserId           Sylius admin who confirmed, recorded on the `detach` row (D17)
     *
     * @return StartAdditionalOrderReport outcome, refusal, correlation id and the detached order's identifiers
     */
    public function __invoke(int $shipmentId, string $postedExternalOrderId, bool $confirmed, ?int $adminUserId): StartAdditionalOrderReport
    {
        $correlationId = CorrelationId::generate();

        if (!$this->enabled) {
            return $this->refused(StartAdditionalOrderRefusal::Disabled, $shipmentId, $correlationId);
        }

        $lock = ShipmentLocks::operation($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(StartAdditionalOrderRefusal::Busy, $shipmentId, $correlationId);
        }

        try {
            $report = $this->guardedStart($shipmentId, $postedExternalOrderId, $confirmed, $adminUserId, $correlationId);
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId, $shipmentId);
        }

        if ($report->isStarted() && null !== $report->externalOrderId && null !== $report->environment) {
            $this->events->publish(new ShipmentDetached(
                $shipmentId,
                $report->externalOrderId,
                $report->orderNumber,
                $report->environment->value,
                $report->simulated,
                $report->correlationId,
                $this->clock->now(),
            ));
        }

        return $report;
    }

    private function guardedStart(int $shipmentId, string $postedExternalOrderId, bool $confirmed, ?int $adminUserId, string $correlationId): StartAdditionalOrderReport
    {
        $now = $this->clock->now();

        // Read by the pair (shipment, posted id): a detached order or an order of another shipment is no slot order.
        $record = $this->store->lookupOrder($shipmentId, $postedExternalOrderId);
        if (null === $record || $record->detached || ShipmentRecord::STATE_CREATED !== $record->effectiveState($now)) {
            return $this->refused(StartAdditionalOrderRefusal::NotCreated, $shipmentId, $correlationId);
        }
        if (PolkurierOrderStatus::Cancelled === $record->status->status()) {
            return $this->refused(StartAdditionalOrderRefusal::RemotelyCancelled, $shipmentId, $correlationId, $record);
        }
        if (!$confirmed) {
            return $this->refused(StartAdditionalOrderRefusal::NotConfirmed, $shipmentId, $correlationId, $record);
        }
        if (!$this->eligibility->eligibility($shipmentId)->isOpen()) {
            return $this->refused(StartAdditionalOrderRefusal::NotEditable, $shipmentId, $correlationId, $record);
        }

        try {
            $this->store->detach($shipmentId, $record->externalOrderId, $record->version, new DetachRecord($correlationId, $adminUserId, $now));
        } catch (SubmissionConflictException) {
            return $this->refused(StartAdditionalOrderRefusal::Conflict, $shipmentId, $correlationId, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values, the frozen request included.
            $this->logger->critical('Polkurier order could not be detached for an additional order.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'external_order_id' => $record->externalOrderId,
                'exception_class' => get_debug_type($exception),
            ]);

            throw $exception;
        }

        $this->logger->info('Polkurier order detached for an additional order.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record->externalOrderId,
            'environment' => $record->environment->value,
            'simulated' => $record->simulated,
            'order_number' => $record->orderNumber,
        ]);

        return new StartAdditionalOrderReport(
            StartAdditionalOrderOutcome::Started,
            $correlationId,
            null,
            $record->externalOrderId,
            $record->orderNumber,
            $record->environment,
            $record->simulated,
        );
    }

    private function refused(
        StartAdditionalOrderRefusal $refusal,
        int $shipmentId,
        string $correlationId,
        ?ShipmentRecord $record = null,
    ): StartAdditionalOrderReport {
        $this->logger->info('Polkurier additional order refused.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record?->externalOrderId,
            'refusal' => $refusal->value,
        ]);

        return new StartAdditionalOrderReport(StartAdditionalOrderOutcome::Refused, $correlationId, $refusal, null, $record?->orderNumber);
    }
}
