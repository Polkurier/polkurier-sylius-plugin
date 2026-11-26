<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Status;

use Polkurier\SyliusPlugin\Application\Port\Result\FoundOrder;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * One successful reading of an order's status, the single input of ShipmentStatusStore::recordStatus() (R8).
 *
 * The manual refresh and the cron run build it from the `get_orders` row (FoundOrder); a webhook receiver, should
 * one come after the MVP (ADR-0016 Q11), would build the same object. It carries the code and the two dates, and
 * (R8 S4) the waybills, tracking URL and shipment code of the row, which the store copies only into fields that are
 * still empty, so a label generated after create_order reaches the order. Never the localized status text of the API.
 *
 * @internal
 */
final class StatusObservation
{
    /**
     * @param string|null             $code        raw `status_code`, a status token; null when the row had none
     * @param \DateTimeImmutable|null $statusDate  when the carrier status was set
     * @param \DateTimeImmutable|null $deliveredAt delivery time
     * @param \DateTimeImmutable      $observedAt  when the plugin read it
     * @param list<string>            $waybills     waybill numbers of the row (SubmittedOrder::TOKEN_PATTERN), the default first
     * @param string|null             $trackingUrl  https tracking URL of the row
     * @param string|null             $shipmentCode shipment code of the row (SubmittedOrder::TOKEN_PATTERN)
     *
     * @throws \InvalidArgumentException for a code that is not a status token, or a waybill, tracking URL or shipment
     *                                   code of an unexpected shape
     */
    public function __construct(
        public readonly ?string $code,
        public readonly ?\DateTimeImmutable $statusDate,
        public readonly ?\DateTimeImmutable $deliveredAt,
        public readonly \DateTimeImmutable $observedAt,
        public readonly array $waybills = [],
        public readonly ?string $trackingUrl = null,
        public readonly ?string $shipmentCode = null,
    ) {
        if (null !== $code && 1 !== preg_match(FoundOrder::STATUS_CODE_PATTERN, $code)) {
            throw new \InvalidArgumentException('The status code is not a status token.');
        }
        if (!array_is_list($waybills) || \count($waybills) > SubmittedOrder::MAX_WAYBILLS || !array_all($waybills, self::isToken(...))) {
            throw new \InvalidArgumentException('The waybill numbers have an unexpected shape.');
        }
        if (null !== $trackingUrl && !SubmittedOrder::isHttpsUrl($trackingUrl)) {
            throw new \InvalidArgumentException('The tracking URL must be an https URL.');
        }
        if (null !== $shipmentCode && !self::isToken($shipmentCode)) {
            throw new \InvalidArgumentException('The shipment code has an unexpected shape.');
        }
    }

    /**
     * The observation of a `get_orders` row read at $observedAt.
     *
     * The row comes from an untrusted API: values of an unexpected shape are dropped (the whole waybill list when
     * one number is malformed, so the default waybill is never shifted), never stored.
     */
    public static function fromFoundOrder(FoundOrder $order, \DateTimeImmutable $observedAt): self
    {
        $waybills = \count($order->waybills) <= SubmittedOrder::MAX_WAYBILLS && array_all($order->waybills, self::isToken(...)) ? $order->waybills : [];
        $trackingUrl = null !== $order->trackingUrl && SubmittedOrder::isHttpsUrl($order->trackingUrl) ? $order->trackingUrl : null;
        $shipmentCode = null !== $order->shipmentCode && self::isToken($order->shipmentCode) ? $order->shipmentCode : null;

        return new self($order->statusCode, $order->statusDate, $order->deliveredAt, $observedAt, $waybills, $trackingUrl, $shipmentCode);
    }

    /** The default waybill of the row: its first number, or null when the label is not generated yet. */
    public function defaultWaybill(): ?string
    {
        return $this->waybills[0] ?? null;
    }

    /**
     * The observation as it may be stored next to the waybill the order already holds.
     *
     * The tracking URL and the shipment code of a row describe the parcel of its default waybill. When the order
     * already holds a waybill and the row reads another one (or none), they belong to a parcel the order does not
     * show, so they are dropped; the store then never pairs the kept waybill with a link to a different parcel.
     * With no stored waybill, or the same one, the observation is returned unchanged.
     *
     * @param string|null $storedWaybill default waybill the order holds now; null when it has none
     */
    public function forStoredWaybill(?string $storedWaybill): self
    {
        if (null === $storedWaybill || $storedWaybill === $this->defaultWaybill() || (null === $this->trackingUrl && null === $this->shipmentCode)) {
            return $this;
        }

        return new self($this->code, $this->statusDate, $this->deliveredAt, $this->observedAt, $this->waybills);
    }

    private static function isToken(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $value);
    }

    public function status(): PolkurierOrderStatus
    {
        return PolkurierOrderStatus::fromCode($this->code);
    }
}
