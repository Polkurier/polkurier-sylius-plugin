<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\OrderList;

use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * One entry of the order list quick action (ADR-0026): a shipment worth opening and how to present it.
 *
 * The single place of the rule that decides whether a shipment gets the action (D4, D5): an order past the draft is
 * always shown, whatever the Sylius states, because the admin must reach its label, status and cancellation; a draft is
 * shown only while DraftEligibility allows a new order and the shipping method is mapped in the order's channel or a
 * draft row already exists. Pure: no I/O, used by the admin Twig runtime of the order list.
 *
 * ADR-0038: the state is the effective one (a `submitting` or `cancelling` row stalled longer than
 * ShipmentRecord::STALE_AFTER_SECONDS reads as uncertain, K5), a created order carries its carrier status, which colours
 * the icon (K4), and a regular draft is flagged "to send" (K2). The "Polkurier" filter (OrderShipmentFilter) expresses
 * the same rules in DQL; OrderListFilterTest keeps the two in step.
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

    /** Carrier statuses of a created order that change its tone: cancelled by Polkurier, a delivery problem, a return. */
    private const STATUS_TONES = [
        'A' => 'danger',
        'W' => 'warning',
        'Z' => 'warning',
    ];

    /**
     * @param int                 $shipmentId       id of the Sylius shipment, the `{id}` of the shipment page route
     * @param OrderListTargetKind $kind             what the page will show
     * @param string|null         $polkurierState   raw state of the active row, one of the plugin's known states for Order
     * @param string|null         $orderNumber      Polkurier order number, when known
     * @param bool                $simulated        the order was created on the mock transport
     * @param int                 $additionalOrders live detached orders next to it (ADR-0024)
     * @param string|null         $statusCode       carrier status code of a created order, only a code the plugin knows
     * @param bool                $toSend           a regular draft waiting for its order (ADR-0038 K2): Sylius allows it
     *                                              without a warning and nothing was sent for this shipment yet
     */
    private function __construct(
        public readonly int $shipmentId,
        public readonly OrderListTargetKind $kind,
        public readonly ?string $polkurierState,
        public readonly ?string $orderNumber,
        public readonly bool $simulated,
        public readonly int $additionalOrders,
        public readonly ?string $statusCode = null,
        public readonly bool $toSend = false,
    ) {
    }

    /**
     * The target of a shipment, or null when the list shows nothing for it.
     *
     * @param OrderShipmentState      $state the shipment as read by OrderShipmentStatesReader
     * @param \DateTimeImmutable|null $now   the time a stalled operation is measured against; null keeps the raw state
     *
     * @return self|null null for a shipment without an order whose draft is closed (cancelled order or shipment, cart,
     *                   unknown Sylius state) or whose method is not mapped and has no draft row yet
     */
    public static function of(OrderShipmentState $state, ?\DateTimeImmutable $now = null): ?self
    {
        $additional = max(0, $state->detachedLiveOrders);
        $rowState = $state->polkurierState;

        if (null !== $rowState && self::STATE_DRAFT !== $rowState) {
            $known = \in_array($rowState, self::ORDER_STATES, true);
            if (!$known) {
                return new self($state->shipmentId, OrderListTargetKind::Blocked, null, null, false, $additional);
            }
            $effective = null === $now ? $rowState : self::effectiveState($state, $now);
            $status = PolkurierOrderStatus::fromCode($state->statusCode);

            return new self(
                $state->shipmentId,
                OrderListTargetKind::Order,
                $effective,
                self::orderNumber($state->orderNumber),
                $state->simulated,
                $additional,
                ShipmentRecord::STATE_CREATED === $effective && PolkurierOrderStatus::Unknown !== $status ? $status->value : null,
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

        $eligibility = DraftEligibility::of($state->orderState, $state->shipmentState);

        return new self(
            $state->shipmentId,
            OrderListTargetKind::Draft,
            null,
            null,
            false,
            0,
            toSend: DraftEligibility::Open === $eligibility,
        );
    }

    /**
     * Bootstrap colour of the icon: `success`, `info`, `warning`, `danger` or `secondary`.
     *
     * Created is green, an operation in flight azure, an uncertain outcome orange, a blocked row red and a draft
     * neutral; a draft next to live additional parcels takes the green of its orders. A created order cancelled by
     * Polkurier turns red, and one with a delivery problem or a return orange (ADR-0038 K4).
     */
    public function tone(): string
    {
        return match ($this->kind) {
            OrderListTargetKind::Order => self::STATUS_TONES[$this->statusCode ?? '']
                ?? self::ORDER_TONES[$this->polkurierState ?? ''] ?? 'secondary',
            OrderListTargetKind::AdditionalDraft => 'success',
            OrderListTargetKind::Blocked => 'danger',
            OrderListTargetKind::Draft => 'secondary',
        };
    }

    /**
     * The state of the active row as the shipment page reads it (ShipmentRecord::effectiveState): a `submitting` or
     * `cancelling` row older than STALE_AFTER_SECONDS, or without its claim time, is uncertain.
     */
    private static function effectiveState(OrderShipmentState $state, \DateTimeImmutable $now): string
    {
        $rowState = (string) $state->polkurierState;
        $claimed = match ($rowState) {
            ShipmentRecord::STATE_SUBMITTING => $state->submittedAt,
            ShipmentRecord::STATE_CANCELLING => $state->cancelRequestedAt,
            default => false,
        };
        if (false === $claimed) {
            return $rowState;
        }
        if (null !== $claimed && $now->getTimestamp() - $claimed->getTimestamp() <= ShipmentRecord::STALE_AFTER_SECONDS) {
            return $rowState;
        }

        return ShipmentRecord::STATE_SUBMITTING === $rowState ? ShipmentRecord::STATE_UNKNOWN : ShipmentRecord::STATE_CANCEL_UNKNOWN;
    }

    private static function orderNumber(?string $number): ?string
    {
        $number = null === $number ? '' : trim($number);

        return '' === $number ? null : $number;
    }
}
