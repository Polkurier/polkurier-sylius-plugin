<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

/**
 * One live `polkurier_shipment` row of a shipment on the bulk page (ADR-0028 K14, K15): the active row past `draft`
 * or a detached order that is not `cancelled`.
 *
 * Read by BulkSelectionReader for every shipment of the selection at once and used by the Sylius admin bulk page to
 * classify the rows (state, live detached orders) and to build the combined label groups. Holds states, ids, the
 * Polkurier order number and the number of waybills only: no frozen request, no recipient data, no prices.
 *
 * @internal
 */
final readonly class BulkLiveOrder
{
    /**
     * @param int         $rowId           id of the `polkurier_shipment` row
     * @param int         $shipmentId      Sylius shipment id
     * @param bool        $active          the shipment's slot (`active_marker = 1`); false for a detached order (ADR-0024)
     * @param string      $state           raw row state, e.g. `created`, `submitting`, `unknown`
     * @param string|null $externalOrderId external_order_id of the attempt, null when the row has none
     * @param string|null $orderNumber     Polkurier order number, when known
     * @param int         $waybillCount    number of waybills recorded for the order
     * @param string|null $environment     environment recorded on the row (`sandbox`, `production`), raw
     * @param bool        $simulated       the order was created on the mock transport
     * @param string|null $statusCode      last Polkurier status code read, e.g. `A` for cancelled on the service side
     */
    public function __construct(
        public int $rowId,
        public int $shipmentId,
        public bool $active,
        public string $state,
        public ?string $externalOrderId,
        public ?string $orderNumber,
        public int $waybillCount,
        public ?string $environment,
        public bool $simulated,
        public ?string $statusCode,
    ) {
    }
}
