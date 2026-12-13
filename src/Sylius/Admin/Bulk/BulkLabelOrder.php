<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

/**
 * One created Polkurier order offered for a combined label (ADR-0028 K14, K15), or one the page names as excluded.
 *
 * Built by BulkLabelGroups from a live row; carries ids, numbers and counts only. `reason` is null for an eligible
 * order and a short code for an excluded one (`not_created`, `no_waybill`, `cancelled`, `other_transport`,
 * `no_number`), so the plugin never drops an order silently (invariant 5).
 *
 * @internal
 */
final readonly class BulkLabelOrder
{
    /**
     * @param int         $shipmentId      Sylius shipment id
     * @param string      $orderNumber     Sylius order number
     * @param string      $channelCode     channel of the order
     * @param string|null $externalOrderId external_order_id of the Polkurier order
     * @param string|null $polkurierNumber Polkurier order number
     * @param int         $parcels         waybills recorded, i.e. labels expected
     * @param bool        $detached        an additional order next to the shipment's slot (ADR-0024)
     * @param string|null $reason          why the order cannot join a combined label; null when it can
     */
    public function __construct(
        public int $shipmentId,
        public string $orderNumber,
        public string $channelCode,
        public ?string $externalOrderId,
        public ?string $polkurierNumber,
        public int $parcels,
        public bool $detached,
        public ?string $reason = null,
    ) {
    }

    /** The posted value of the order in the labels form: `shipmentId:externalOrderId`. */
    public function itemValue(): string
    {
        return $this->shipmentId . ':' . $this->externalOrderId;
    }
}
