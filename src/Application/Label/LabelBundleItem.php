<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

/**
 * One order selected for a combined label (ADR-0028 K14): the Sylius shipment, the external_order_id of the Polkurier
 * order the administrator saw on the page (the slot's or a detached one, K15) and the channel of the Sylius order,
 * whose profile for the recorded environment is used (invariant 6).
 *
 * Input of FetchLabelBundle, built by the admin action from the posted selection; carries ids only.
 *
 * @internal
 */
final class LabelBundleItem
{
    /**
     * @param int    $shipmentId      Sylius shipment id
     * @param string $externalOrderId external_order_id of the order whose label is wanted
     * @param string $channelCode     channel of the Sylius order the shipment belongs to
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly string $externalOrderId,
        public readonly string $channelCode,
    ) {
    }
}
