<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Read-only answer to "which Polkurier waybill belongs in the tracking code of this Sylius shipment", used when the
 * shipment is shipped with an empty tracking field (R6c, ADR-0013 F10).
 *
 * The admin "Ship" form rendered before the plugin copied the waybill submits an empty field, and the Sylius flush
 * would wipe the number. ShipTrackingListener asks this service at the `ship` transition and sets the result on the
 * shipment entity itself. The owner follows the same rule as SyncShipmentTracking (TrackingOwner, ADR-0024 H10) and
 * only an order in the `created` state counts: an order still being created, being cancelled or in doubt gives
 * nothing. No lock is taken: it only reads committed rows. Never throws, so the plugin cannot block shipping.
 * Logs (channel `polkurier`) carry the shipment id and the waybill, never the tracking text typed by the merchant.
 *
 * @internal
 */
final class ResolveTrackingWaybill
{
    public function __construct(
        private readonly ShipmentSubmissionStore $store,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Returns the default waybill of the order that owns the shipment's tracking code.
     *
     * Costs two indexed reads (detached orders and the slot). A store failure is logged and gives null.
     *
     * @param int $shipmentId Sylius shipment id
     *
     * @return string|null the waybill, or null when no created, non-simulated order with a waybill owns the field
     */
    public function __invoke(int $shipmentId): ?string
    {
        try {
            $candidates = $this->store->detachedOrdersOf($shipmentId)->orders;
            $slot = $this->store->find($shipmentId);
            if (null !== $slot && !$slot->detached) {
                $candidates[] = $slot;
            }

            $owner = TrackingOwner::among($candidates);
            if (null === $owner || ShipmentRecord::STATE_CREATED !== $owner->effectiveState($this->clock->now())) {
                return null;
            }

            $waybill = $owner->waybills[0];
            $this->logger->info('Polkurier waybill filled into the empty tracking code at the Sylius ship transition.', [
                'shipment_id' => $shipmentId,
                'waybill' => $waybill,
            ]);

            return $waybill;
        } catch (\Throwable $e) {
            $this->logger->error('Polkurier waybill could not be resolved for the Sylius ship transition.', [
                'shipment_id' => $shipmentId,
                'exception_class' => $e::class,
            ]);

            return null;
        }
    }
}
