<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Label\LabelFetchAttempt;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;

/**
 * Audit of `get_label` and `get_protocol` calls (R7, R7b, ADR-0015 Q6): one `polkurier_shipment_attempt` row per call, with no change to
 * the shipment row. Implemented by the same classes as ShipmentSubmissionStore and on the same tables; no migration
 * (operation `string(32)`, result `string(16)`, the unique marker stays NULL).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentLabelStore
{
    /**
     * Adds the `get_label` or `get_protocol` row (the operation of the attempt) of one call, attached to the shipment row that holds (or, after a cancellation, held)
     * the order with that external_order_id, so it moves with the order's other attempts.
     *
     * @param int               $shipmentId      Sylius shipment id
     * @param string            $externalOrderId external_order_id of the order whose label or protocol was asked for
     * @param LabelFetchAttempt $attempt         result, profile, correlation id, admin and times of the call
     *
     * @throws SubmissionConflictException when the shipment has no order with that external_order_id (or the admin
     *                                     user vanished)
     */
    public function recordLabelFetch(int $shipmentId, string $externalOrderId, LabelFetchAttempt $attempt): void;
}
