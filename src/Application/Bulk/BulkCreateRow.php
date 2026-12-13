<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentReport;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingSyncReport;

/**
 * Result of one shipment of a bulk run, for the bulk result page (ADR-0028 K5, K11).
 *
 * @internal
 */
final class BulkCreateRow
{
    /**
     * @param int                       $shipmentId Sylius shipment id
     * @param BulkRowOutcome            $outcome    what happened to the row
     * @param CreateShipmentReport|null $report     the CreateShipment report; null when CreateShipment was not called
     * @param TrackingSyncReport|null   $tracking   waybill copy into Sylius (K21); only for a created and recorded order
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly BulkRowOutcome $outcome,
        public readonly ?CreateShipmentReport $report = null,
        public readonly ?TrackingSyncReport $tracking = null,
    ) {
    }
}
