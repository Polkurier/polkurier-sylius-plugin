<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\OrderList;

use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;

/**
 * One entry of the order list quick action (ADR-0026): a shipment worth opening and how to present it.
 *
 * The single place of the rule that decides whether a shipment gets the action (D4, D5): an order past the draft is
 * always shown, whatever the Sylius states, because the admin must reach its label, status and cancellation; a draft is
 * shown only while DraftEligibility allows a new order and the shipping method is mapped in the order's channel or a
 * draft row already exists. Pure: no I/O, used by the admin Twig runtime of the order list.
 *
 * @internal
 */
final class OrderListTarget
{
    /** State of an active row that holds only the draft (PolkurierShipmentInterface::STATE_DRAFT). */
    private const STATE_DRAFT = 'draft';

    /** States of an active row that hold a Polkurier order (the plugin's known states past `draft`, without `cancelled`). */
    private const ORDER_STATES = [
        ShipmentRecord::STATE_SUBMITTING,
        ShipmentRecord::STATE_CREATED,
        ShipmentRecord::STATE_UNKNOWN,
        ShipmentRecord::STATE_CANCELLING,
        ShipmentRecord::STATE_CANCEL_UNKNOWN,
    ];

    /** Tone of each order state, as the shipment card of the order page colours it. */
    private const ORDER_TONES = [
        ShipmentRecord::STATE_SUBMITTING => 'info',
        ShipmentRecord::STATE_CREATED => 'success',
        ShipmentRecord::STATE_UNKNOWN => 'warning',
        ShipmentRecord::STATE_CANCELLING => 'info',
        ShipmentRecord::STATE_CANCEL_UNKNOWN => 'warning',
    ];

    /**
     * @param int                 $shipmentId       id of the Sylius shipment, the `{id}` of the shipment page route
     * @param OrderListTargetKind $kind             what the page will show
     * @param string|null         $polkurierState   raw state of the active row, one of the plugin's known states for Order
     * @param string|null         $orderNumber      Polkurier order number, when known
     * @param bool                $simulated        the order was created on the mock transport
     * @param int                 $additionalOrders live detached orders next to it (ADR-0024)
     */
    private function __construct(
        public readonly int $shipmentId,
        public readonly OrderListTargetKind $kind,
        public readonly ?string $polkurierState,
        public readonly ?string $orderNumber,
        public readonly bool $simulated,
        public readonly int $additionalOrders,
    ) {
    }

    /**
     * The target of a shipment, or null when the list shows nothing for it.
     *
     * @param OrderShipmentState $state the shipment as read by OrderShipmentStatesReader
     *
     * @return self|null null for a shipment without an order whose draft is closed (cancelled order or shipment, cart,
     *                   unknown Sylius state) or whose method is not mapped and has no draft row yet
     */
    public static function of(OrderShipmentState $state): ?self
    {
        $additional = max(0, $state->detachedLiveOrders);
        $rowState = $state->polkurierState;

        if (null !== $rowState && self::STATE_DRAFT !== $rowState) {
            $known = \in_array($rowState, self::ORDER_STATES, true);

            return new self(
                $state->shipmentId,
                $known ? OrderListTargetKind::Order : OrderListTargetKind::Blocked,
                $known ? $rowState : null,
                $known ? self::orderNumber($state->orderNumber) : null,
                $known && $state->simulated,
                $additional,
            );
        }

        if ($additional > 0) {
            // Live additional parcels must stay reachable even when Sylius no longer allows a new order.
            return new self($state->shipmentId, OrderListTargetKind::AdditionalDraft, null, null, false, $additional);
        }

        if (!DraftEligibility::of($state->orderState, $state->shipmentState)->isOpen()) {
            return null;
        }
        if (!$state->mapped && null === $rowState) {
            return null;
        }

        return new self($state->shipmentId, OrderListTargetKind::Draft, null, null, false, 0);
    }

    /**
     * Bootstrap colour of the icon: `success`, `info`, `warning`, `danger` or `secondary`.
     *
     * Created is green, an operation in flight azure, an uncertain outcome orange, a blocked row red and a draft
     * neutral; a draft next to live additional parcels takes the green of its orders.
     */
    public function tone(): string
    {
        return match ($this->kind) {
            OrderListTargetKind::Order => self::ORDER_TONES[$this->polkurierState ?? ''] ?? 'secondary',
            OrderListTargetKind::AdditionalDraft => 'success',
            OrderListTargetKind::Blocked => 'danger',
            OrderListTargetKind::Draft => 'secondary',
        };
    }

    private static function orderNumber(?string $number): ?string
    {
        $number = null === $number ? '' : trim($number);

        return '' === $number ? null : $number;
    }
}
