<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * One order returned by OrderQuery (R6 S3): identifiers, status and waybills, never addresses.
 *
 * Built by the adapter from an untrusted answer: the order number matches SubmittedOrder::ORDER_NUMBER_PATTERN
 * (checked here), waybills and tokens SubmittedOrder::TOKEN_PATTERN, the tracking URL is https. `cancelled`
 * is the adapter's reading of the status; an unknown status is not cancelled (it counts as active).
 *
 * Since R8 (ADR-0016) it also carries what status sync needs: the raw status code even when the SDK does not
 * know it (STATUS_CODE_PATTERN, checked here), the status date and the delivery date. The adapter drops
 * implausible dates, so a date here is one the plugin may store.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class FoundOrder
{
    /** Shape of a raw status code worth keeping: short, upper-case letters and digits (column `varchar(8)`). */
    public const STATUS_CODE_PATTERN = '/^[A-Z0-9]{1,8}$/';

    /** @var list<string> */
    public readonly array $waybills;

    /**
     * @param string                  $orderNumber     Polkurier order number
     * @param bool                    $cancelled       whether the status says the order was cancelled
     * @param string|null             $statusCode      raw status code (STATUS_CODE_PATTERN), also when the plugin does not know it
     * @param list<string>            $waybills        waybill numbers, at most SubmittedOrder::MAX_WAYBILLS
     * @param string|null             $trackingUrl     https tracking URL
     * @param int|null                $netPriceMinor   net price in grosze, when the list carries it
     * @param int|null                $grossPriceMinor gross price in grosze, when the list carries it
     * @param string|null             $shipmentCode    shipment code
     * @param string|null             $serviceCode     courier/service code of the order, when given
     * @param \DateTimeImmutable|null $createdAt       creation time, when readable
     * @param bool                    $simulated       whether the mock transport answered
     * @param \DateTimeImmutable|null $statusDate      when the current status was set, when readable and plausible
     * @param \DateTimeImmutable|null $deliveredAt     delivery time, when the service reports one
     *
     * @throws \InvalidArgumentException when the order number or the status code has an unexpected shape
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly bool $cancelled,
        public readonly ?string $statusCode = null,
        array $waybills = [],
        public readonly ?string $trackingUrl = null,
        public readonly ?int $netPriceMinor = null,
        public readonly ?int $grossPriceMinor = null,
        public readonly ?string $shipmentCode = null,
        public readonly ?string $serviceCode = null,
        public readonly ?\DateTimeImmutable $createdAt = null,
        public readonly bool $simulated = false,
        public readonly ?\DateTimeImmutable $statusDate = null,
        public readonly ?\DateTimeImmutable $deliveredAt = null,
    ) {
        if (1 !== preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $orderNumber)) {
            throw new \InvalidArgumentException('The order number has an unexpected shape.');
        }
        if (null !== $statusCode && 1 !== preg_match(self::STATUS_CODE_PATTERN, $statusCode)) {
            throw new \InvalidArgumentException('The status code has an unexpected shape.');
        }
        $this->waybills = array_values($waybills);
    }

    /**
     * The status in the plugin's vocabulary.
     *
     * @return PolkurierOrderStatus Unknown for a code the plugin does not know or no code at all
     */
    public function status(): PolkurierOrderStatus
    {
        return PolkurierOrderStatus::fromCode($this->statusCode);
    }

    /** The order as SubmittedOrder, to record it like a created one; unknown fields stay empty. */
    public function toSubmittedOrder(): SubmittedOrder
    {
        return new SubmittedOrder(
            $this->orderNumber,
            $this->waybills,
            $this->trackingUrl,
            $this->netPriceMinor,
            $this->grossPriceMinor,
            null,
            false,
            $this->shipmentCode,
            null,
            $this->simulated,
        );
    }
}
