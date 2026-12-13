<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Bulk\BulkLiveOrder;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * One Sylius shipment of a bulk selection with what the bulk page knows about it without any further query
 * (ADR-0028 W5): the shipment (order and channel fetch-joined), the active Polkurier row's state, the live detached
 * orders and every live order (slot and detached, K15).
 *
 * Built by BulkSelectionLoader, read by BulkReviewBuilder and the bulk POST actions. Holds the ORM shipment for the
 * draft builder only; nothing of it is ever written to the session or the logs.
 *
 * @internal
 */
final readonly class BulkSelectedShipment
{
    /**
     * @param ShipmentInterface    $shipment        the shipment, with its order and channel loaded
     * @param int                  $shipmentId      Sylius shipment id
     * @param int                  $orderId         Sylius order id
     * @param string               $orderNumber     Sylius order number (shown and stored with the results)
     * @param string               $channelCode     channel of the order, whose profile every action of the row uses
     * @param string|null          $activeState     raw state of the active Polkurier row past `draft`; null for a draft
     * @param int                  $liveDetached    live detached orders of the shipment (ADR-0024)
     * @param list<BulkLiveOrder>  $orders          every live Polkurier order of the shipment, slot first when it exists
     * @param list<int>|null       $labelRowIds     labels mode: the `polkurier_shipment` row ids of this shipment the admin
     *                                              ticked on the Zlecenia list; null in orders mode (every live order is a
     *                                              label candidate)
     */
    public function __construct(
        public ShipmentInterface $shipment,
        public int $shipmentId,
        public int $orderId,
        public string $orderNumber,
        public string $channelCode,
        public ?string $activeState,
        public int $liveDetached,
        public array $orders,
        public ?array $labelRowIds = null,
    ) {
    }
}
