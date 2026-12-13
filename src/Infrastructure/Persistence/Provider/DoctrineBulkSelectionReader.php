<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Bulk\BulkLiveOrder;
use Polkurier\SyliusPlugin\Application\Port\BulkSelectionReader;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * BulkSelectionReader over `polkurier_shipment` (ADR-0028 W5).
 *
 * Infrastructure adapter behind the Sylius admin bulk shipping page: one SELECT per method on the DBAL connection,
 * whatever the number of shipments. Only states, ids, the order number and the waybill list (counted, never returned)
 * are selected; the frozen request, the draft edits and prices are not. Every value is read tolerantly, so a corrupted
 * row degrades instead of failing the page, and the result is bounded by a hard LIMIT. Read only; ids are bound.
 *
 * @internal
 */
final class DoctrineBulkSelectionReader implements BulkSelectionReader
{
    /** Upper bound of rows per call; far above `bulk.max_shipments` (max 200), it only bounds a corrupted data set. */
    public const LIMIT = 2000;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function shipmentsOfRows(array $rowIds): array
    {
        $ids = self::ids($rowIds);
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, shipment_id FROM polkurier_shipment WHERE id IN (:ids) ORDER BY id LIMIT ' . self::LIMIT,
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $shipments = [];
        foreach ($rows as $row) {
            $rowId = self::int($row['id']);
            $shipmentId = self::int($row['shipment_id']);
            if ($rowId > 0 && $shipmentId > 0) {
                $shipments[$rowId] = $shipmentId;
            }
        }

        return $shipments;
    }

    public function liveOrdersOf(array $shipmentIds): array
    {
        $ids = self::ids($shipmentIds);
        if ([] === $ids) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, shipment_id, active_marker, state, external_order_id, order_number, waybills, environment, simulated, polkurier_status_code'
            . ' FROM polkurier_shipment'
            . ' WHERE shipment_id IN (:ids)'
            . ' AND ((active_marker = 1 AND state <> :draft) OR (active_marker IS NULL AND state <> :cancelled))'
            . ' ORDER BY shipment_id, id LIMIT ' . self::LIMIT,
            ['ids' => $ids, 'draft' => PolkurierShipmentInterface::STATE_DRAFT, 'cancelled' => PolkurierShipmentInterface::STATE_CANCELLED],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $orders = [];
        foreach ($rows as $row) {
            $rowId = self::int($row['id']);
            $shipmentId = self::int($row['shipment_id']);
            $state = self::string($row['state']);
            if ($rowId <= 0 || $shipmentId <= 0 || null === $state) {
                continue;
            }
            $orders[] = new BulkLiveOrder(
                $rowId,
                $shipmentId,
                1 === self::int($row['active_marker']),
                $state,
                self::string($row['external_order_id']),
                self::string($row['order_number']),
                self::waybillCount($row['waybills']),
                self::string($row['environment']),
                0 !== self::int($row['simulated']),
                self::string($row['polkurier_status_code']),
            );
        }

        return $orders;
    }

    /**
     * @param array<mixed> $ids
     *
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => \is_int($id) && $id > 0)));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }

    /** Number of non-empty waybill strings in the stored JSON list; anything unreadable counts none. */
    private static function waybillCount(mixed $value): int
    {
        if (!\is_string($value) || '' === $value) {
            return 0;
        }

        try {
            $decoded = json_decode($value, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 0;
        }

        return \is_array($decoded) ? \count(array_filter($decoded, static fn (mixed $waybill): bool => \is_string($waybill) && '' !== trim($waybill))) : 0;
    }
}
