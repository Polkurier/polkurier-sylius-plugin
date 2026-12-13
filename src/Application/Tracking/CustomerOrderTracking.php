<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Tracking;

use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * What the customer may see about one live Polkurier order of a shipment on the shop account order page (ADR-0025).
 *
 * Read model returned by CustomerTrackingReader and rendered by the shop's OrderTrackingRuntime. It carries only the
 * whitelisted values of invariant 3: the status as a domain enum (never the raw code), the dates of the status snapshot,
 * the waybill numbers and the carrier tracking link; never the Polkurier order number, prices, service or environment.
 * The stored values were checked when they were written, but the shop treats them as untrusted again: waybill numbers
 * that break SubmittedOrder::TOKEN_PATTERN are dropped and the link is kept only when the customer can open it (K10).
 *
 * @internal
 */
final class CustomerOrderTracking
{
    /**
     * Hosts whose tracking pages ask the customer to log in (docs/api-contracts.md Q38); their links are hidden, because
     * a login prompt is of no use to the customer. Compared case-insensitively with the host of the link.
     */
    public const LOGIN_REQUIRED_HOSTS = ['portal.suus.com'];

    /** @var list<string> */
    public readonly array $waybills;

    public readonly ?string $trackingUrl;

    /**
     * @param PolkurierOrderStatus    $status      status of the last snapshot; Unknown when not checked yet or not known
     * @param bool                    $checked     whether the status sync has read the order at least once (K7)
     * @param array<mixed>            $waybills    stored waybill numbers, default first; invalid entries are dropped
     * @param string|null             $trackingUrl stored carrier link; kept only when customerLink() accepts it
     * @param \DateTimeImmutable|null $checkedAt   when the status was last read from Polkurier (the "as of" line, K8)
     * @param \DateTimeImmutable|null $deliveredAt when the carrier delivered the parcel, if known (K8)
     */
    public function __construct(
        public readonly PolkurierOrderStatus $status,
        public readonly bool $checked,
        array $waybills = [],
        ?string $trackingUrl = null,
        public readonly ?\DateTimeImmutable $checkedAt = null,
        public readonly ?\DateTimeImmutable $deliveredAt = null,
    ) {
        $clean = [];
        foreach ($waybills as $waybill) {
            if (is_string($waybill) && 1 === preg_match(SubmittedOrder::TOKEN_PATTERN, $waybill) && !in_array($waybill, $clean, true)) {
                $clean[] = $waybill;
            }
        }
        $this->waybills = array_slice($clean, 0, SubmittedOrder::MAX_WAYBILLS);
        $this->trackingUrl = self::customerLink($trackingUrl);
    }

    /**
     * The tracking link a customer may be sent to (K10): an https URL accepted by SubmittedOrder::isHttpsUrl() whose host
     * does not require a login. There is deliberately no host whitelist: Polkurier links to many carriers.
     *
     * @param string|null $url stored tracking URL
     *
     * @return string|null the URL unchanged, or null when it is empty, not https, too long, malformed or login-only
     */
    public static function customerLink(?string $url): ?string
    {
        if (null === $url || '' === $url || !SubmittedOrder::isHttpsUrl($url)) {
            return null;
        }
        $host = strtolower(rtrim((string) parse_url($url, \PHP_URL_HOST), '.'));

        return in_array($host, self::LOGIN_REQUIRED_HOSTS, true) ? null : $url;
    }

    /**
     * Translation key of the customer-facing status label (wording table of ADR-0025, K7, K13). Chosen from the enum, so
     * the raw status code never reaches a translation key or the HTML.
     *
     * @return string a key under `polkurier_sylius.shop.tracking.status`
     */
    public function statusLabelKey(): string
    {
        if (!$this->checked) {
            return 'polkurier_sylius.shop.tracking.status.not_checked';
        }

        return 'polkurier_sylius.shop.tracking.status.' . self::statusKey($this->status);
    }

    /**
     * The customer-facing name of a status, used as the last segment of translation keys (ADR-0025 K13, ADR-0027 K13).
     * Chosen from the enum, so a raw status code never becomes part of a key.
     *
     * @param PolkurierOrderStatus $status the status to name
     *
     * @return string pending, confirmed, awaiting_pickup, in_transit, delivered, returned, exception, cancelled or unknown
     */
    public static function statusKey(PolkurierOrderStatus $status): string
    {
        return match ($status) {
            PolkurierOrderStatus::Pending => 'pending',
            PolkurierOrderStatus::Confirmed => 'confirmed',
            PolkurierOrderStatus::AwaitingPickup => 'awaiting_pickup',
            PolkurierOrderStatus::InTransit => 'in_transit',
            PolkurierOrderStatus::Delivered => 'delivered',
            PolkurierOrderStatus::Returned => 'returned',
            PolkurierOrderStatus::Exception => 'exception',
            PolkurierOrderStatus::Cancelled => 'cancelled',
            PolkurierOrderStatus::Unknown => 'unknown',
        };
    }

    /**
     * Whether the page shows the delivery date (K8): only for a delivered order with a known date.
     *
     * @return bool true when the status is Delivered and deliveredAt is set
     */
    public function showsDeliveryDate(): bool
    {
        return $this->checked && PolkurierOrderStatus::Delivered === $this->status && null !== $this->deliveredAt;
    }
}
