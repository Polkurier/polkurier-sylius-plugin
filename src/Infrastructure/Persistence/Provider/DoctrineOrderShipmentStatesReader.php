<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\OrderList\OrderShipmentState;
use Polkurier\SyliusPlugin\Application\Port\OrderShipmentStatesReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * OrderShipmentStatesReader over `sylius_shipment`, `sylius_order`, `polkurier_shipment` and the shipping method
 * mappings (ADR-0026).
 *
 * Infrastructure adapter behind the quick action of the Sylius admin order list. One SELECT on the DBAL connection for
 * the whole page: the mapping is joined on the order's own channel (invariant 4), the active row on `active_marker = 1`,
 * and the live detached orders of ADR-0024 are counted by a correlated subquery. Only states, ids and the order number
 * are selected (invariant 3); the result is capped by a hard LIMIT and every value is read tolerantly, so a corrupted
 * row degrades to null/false/0 instead of failing the list. Read only; ids are bound parameters. The carrier status
 * code and the two claim times give the icon its effective state and colour (ADR-0038) from the same query.
 *
 * @internal
 */
final class DoctrineOrderShipmentStatesReader implements OrderShipmentStatesReader
{
    /** Upper bound of rows per call; far above one grid page, it only bounds a corrupted or hostile data set. */
    public const LIMIT = 500;

    private const SQL = 'SELECT o.id AS order_id, o.state AS order_state, s.id AS shipment_id, s.state AS shipment_state,'
        . ' CASE WHEN m.id IS NOT NULL AND m.service_code IS NOT NULL AND m.service_code <> \'\' THEN 1 ELSE 0 END AS mapped,'
        . ' p.state AS polkurier_state, p.order_number AS order_number, p.simulated AS simulated,'
        . ' p.polkurier_status_code AS status_code,'
        . ' p.submitted_at AS submitted_at, p.cancel_requested_at AS cancel_requested_at,'
        . ' (SELECT COUNT(d.id) FROM polkurier_shipment d WHERE d.shipment_id = s.id AND d.active_marker IS NULL AND d.state <> :cancelled) AS detached'
        . ' FROM sylius_shipment s'
        . ' INNER JOIN sylius_order o ON o.id = s.order_id'
        . ' LEFT JOIN polkurier_shipment p ON p.shipment_id = s.id AND p.active_marker = 1'
        . ' LEFT JOIN polkurier_shipping_method_mapping m ON m.channel_id = o.channel_id AND m.shipping_method_id = s.method_id'
        . ' WHERE s.order_id IN (:orders)'
        . ' ORDER BY s.order_id, s.id'
        . ' LIMIT ' . self::LIMIT;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function forOrders(array $orderIds): array
    {
        $ids = array_values(array_unique(array_filter($orderIds, static fn (mixed $id): bool => is_int($id) && $id > 0)));
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            self::SQL,
            ['orders' => $ids, 'cancelled' => PolkurierShipmentInterface::STATE_CANCELLED],
            ['orders' => ArrayParameterType::INTEGER],
        );

        $states = [];
        foreach ($rows as $row) {
            $orderId = is_numeric($row['order_id']) ? (int) $row['order_id'] : 0;
            $shipmentId = is_numeric($row['shipment_id']) ? (int) $row['shipment_id'] : 0;
            if ($orderId <= 0 || $shipmentId <= 0) {
                continue;
            }
            $states[$orderId][] = new OrderShipmentState(
                $orderId,
                $shipmentId,
                self::string($row['order_state']),
                self::string($row['shipment_state']),
                self::flag($row['mapped']),
                self::string($row['polkurier_state']),
                self::string($row['order_number']),
                self::flag($row['simulated']),
                is_numeric($row['detached']) ? max(0, (int) $row['detached']) : 0,
                self::string($row['status_code']),
                self::time($row['submitted_at']),
                self::time($row['cancel_requested_at']),
            );
        }

        return $states;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** A DATETIME column as Doctrine's `datetime_immutable` reads it; anything unreadable is null. */
    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || '' === $value) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($value, 0, 19));

        return false === $time ? null : $time;
    }

    private static function flag(mixed $value): bool
    {
        return is_numeric($value) && 0 !== (int) $value;
    }
}
