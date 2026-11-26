<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

/**
 * Outcome of one SyncShipmentTracking run, for the admin presenter and the log (R6 S4, ADR-0013).
 *
 * Carries the waybill the run tried to write (when it got that far), never the tracking text found on the
 * Sylius shipment: that field is free text typed by the merchant.
 *
 * @internal
 */
final class TrackingSyncReport
{
    /**
     * @param TrackingSyncOutcome $outcome       what the run ended with
     * @param string              $correlationId id of this run in the log
     * @param string|null         $waybill       the waybill written or compared; null when the writer was not called
     */
    public function __construct(
        public readonly TrackingSyncOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?string $waybill = null,
    ) {
    }
}
