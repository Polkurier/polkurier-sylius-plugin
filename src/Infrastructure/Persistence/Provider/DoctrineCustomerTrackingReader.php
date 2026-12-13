<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Polkurier\SyliusPlugin\Application\Port\CustomerTrackingReader;
use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * CustomerTrackingReader over `polkurier_shipment`, `sylius_shipment`, `sylius_order` and the channel shipping defaults
 * (ADR-0025 S2).
 *
 * Infrastructure adapter behind the shop's OrderTrackingRuntime. One SELECT on the DBAL connection per order: the
 * channel switch is an inner join on the order's own channel, so a channel with tracking off or without a settings row
 * yields no rows and another channel's settings can never apply (invariant 4). Only the whitelisted columns are
 * selected (invariant 3), the result is capped by a hard LIMIT, and every value is read tolerantly: a broken JSON list
 * or date becomes empty instead of failing the customer's page. Read only; the order id is a bound parameter.
 *
 * @internal
 */
final class DoctrineCustomerTrackingReader implements CustomerTrackingReader
{
    /** Upper bound of rows per order page; far above any real order, it only bounds a corrupted or hostile data set. */
    public const LIMIT = 50;

    /** States of a live Polkurier order: created and not (yet) known to be cancelled (ADR-0024). */
    private const LIVE_STATES = [
        PolkurierShipmentInterface::STATE_CREATED,
        PolkurierShipmentInterface::STATE_CANCELLING,
        PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
    ];

    private const SQL = 'SELECT p.shipment_id, p.polkurier_status_code, p.status_checked_at, p.delivered_at, p.waybills, p.tracking_url'
        . ' FROM polkurier_shipment p'
        . ' INNER JOIN sylius_shipment s ON s.id = p.shipment_id'
        . ' INNER JOIN sylius_order o ON o.id = s.order_id'
        . ' INNER JOIN polkurier_channel_shipping_defaults d ON d.channel_id = o.channel_id AND d.customer_tracking_enabled = 1'
        . ' WHERE o.id = :order AND p.state IN (:states) AND p.simulated = 0'
        . ' ORDER BY p.shipment_id, COALESCE(p.resolved_at, p.submitted_at), p.id'
        . ' LIMIT ' . self::LIMIT;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function liveOrdersOfOrder(int $orderId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::SQL,
            ['order' => $orderId, 'states' => self::LIVE_STATES],
            ['order' => Types::INTEGER, 'states' => ArrayParameterType::STRING],
        );

        $orders = [];
        foreach ($rows as $row) {
            $shipmentId = is_numeric($row['shipment_id']) ? (int) $row['shipment_id'] : null;
            if (null === $shipmentId) {
                continue;
            }
            $checkedAt = self::date($row['status_checked_at']);
            $orders[$shipmentId][] = new CustomerOrderTracking(
                PolkurierOrderStatus::fromCode(is_string($row['polkurier_status_code']) ? $row['polkurier_status_code'] : null),
                null !== $checkedAt,
                self::decodeList($row['waybills']),
                is_string($row['tracking_url']) ? $row['tracking_url'] : null,
                $checkedAt,
                self::date($row['delivered_at']),
            );
        }

        return $orders;
    }

    /**
     * @return array<mixed> the entries of a stored JSON list; empty for invalid JSON or anything but a list
     */
    private static function decodeList(mixed $stored): array
    {
        if (!is_string($stored)) {
            return [];
        }

        try {
            $list = json_decode($stored, true, 3, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($list) && array_is_list($list) ? $list : [];
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || '' === $value) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
