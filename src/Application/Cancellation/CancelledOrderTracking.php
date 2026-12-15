<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Port\ShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Psr\Log\LoggerInterface;

/**
 * Empties the Sylius tracking code that still holds the waybill of a cancelled Polkurier order (R6b, ADR-0013 F14, G11).
 *
 * Application-layer step run by CancelShipment, CheckCancellation and ResolveCancellation after the "cancelled"
 * state was committed. It goes through the ShipmentTrackingWriter port, whose single conditional write keeps any
 * other value and the tracking code of a `shipped` shipment. Mock orders never wrote a waybill (F7), so they are
 * skipped. A failed write must not hide the cancellation itself, so it is logged (channel `polkurier`, ids only) and
 * reported as "not attempted".
 *
 * @internal
 */
final class CancelledOrderTracking
{
    public function __construct(
        private readonly ShipmentTrackingWriter $writer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Clears the tracking code when it holds the cancelled order's default waybill. Never throws.
     *
     * @param ShipmentRecord     $record        the row of the cancelled order as read before the cancellation
     * @param \DateTimeImmutable $now           moment of the write (the shipment's `updated_at`)
     * @param string             $correlationId correlation id of the action, for the logs
     *
     * @return TrackingClear|null the writer's answer; null when the order was simulated, had no waybill or the write failed
     */
    public function clear(ShipmentRecord $record, \DateTimeImmutable $now, string $correlationId): ?TrackingClear
    {
        $waybill = $record->waybills[0] ?? '';
        if ($record->simulated || '' === $waybill) {
            return null;
        }

        try {
            $result = $this->writer->clearIfMatches($record->shipmentId, $waybill, $now);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier waybill of a cancelled order could not be cleared from the Sylius shipment.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $record->shipmentId,
                'external_order_id' => $record->externalOrderId,
                'exception_class' => get_debug_type($exception),
            ]);

            return null;
        }

        $this->logger->info('Polkurier waybill of a cancelled order checked on the Sylius shipment.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $record->shipmentId,
            'external_order_id' => $record->externalOrderId,
            'tracking' => $result->value,
        ]);

        return $result;
    }
}
