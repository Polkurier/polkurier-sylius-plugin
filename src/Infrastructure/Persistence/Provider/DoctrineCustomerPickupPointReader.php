<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Polkurier\SyliusPlugin\Application\Port\CustomerPickupPointReader;
use Polkurier\SyliusPlugin\Application\Port\Result\CustomerPickupPoint;
use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;

/**
 * CustomerPickupPointReader over `sylius_shipment`, `sylius_order`, `polkurier_shipment_pickup_point`, the sent rows of
 * `polkurier_shipment` and the channel shipping defaults (ADR-0035 S5.3).
 *
 * Infrastructure adapter behind the shop's CustomerPickupPointRuntime. One SELECT on the DBAL connection per order,
 * whatever the number of shipments and orders: the checkout point of each shipment, the point each sent order of the
 * shipment went to (`sent_point`, slot and detached alike, ADR-0024) and the carrier logo switch of the order's own
 * channel. Rule K5: a shipment with a sent order shows only the points of its sent orders (none for a courier service:
 * the checkout point does not come back); a shipment without one shows its checkout point, whatever the admin changed
 * in the draft. Only whitelisted columns are selected (invariant 3): never the environment, the cash on delivery flag,
 * the admin's draft (`recipient_point`, `service_override`), the frozen request or recipient data. A row that no longer
 * satisfies the PickupPoint invariants is left out (K7). Capped by a hard LIMIT; the order id is a bound parameter.
 * Read only.
 *
 * @internal
 */
final class DoctrineCustomerPickupPointReader implements CustomerPickupPointReader
{
    /** Upper bound of rows per order; far above any real order, it only bounds a corrupted or hostile data set. */
    public const LIMIT = 50;

    /** States of an order whose request went, or may have gone, to Polkurier (K5). */
    private const SENT_STATES = [
        PolkurierShipmentInterface::STATE_SUBMITTING,
        PolkurierShipmentInterface::STATE_UNKNOWN,
        PolkurierShipmentInterface::STATE_CREATED,
        PolkurierShipmentInterface::STATE_CANCELLING,
        PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
    ];

    private const SQL = 'SELECT s.id AS shipment_id, pp.provider, pp.point_id, pp.name, pp.street, pp.city, pp.postcode, pp.country_code,'
        . ' pp.simulated, ps.id AS sent_order, ps.sent_point, ps.simulated AS sent_simulated,'
        . ' COALESCE(d.carrier_logos_enabled, 0) AS carrier_logos_enabled'
        . ' FROM sylius_shipment s'
        . ' INNER JOIN sylius_order o ON o.id = s.order_id'
        . ' LEFT JOIN polkurier_shipment_pickup_point pp ON pp.shipment_id = s.id'
        . ' LEFT JOIN polkurier_shipment ps ON ps.shipment_id = s.id AND ps.state IN (:sent_states)'
        . ' LEFT JOIN polkurier_channel_shipping_defaults d ON d.channel_id = o.channel_id'
        . ' WHERE o.id = :order AND (pp.shipment_id IS NOT NULL OR ps.id IS NOT NULL)'
        . ' ORDER BY s.id, COALESCE(ps.resolved_at, ps.submitted_at), ps.id'
        . ' LIMIT ' . self::LIMIT;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function pointsOfOrder(int $orderId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::SQL,
            ['order' => $orderId, 'sent_states' => self::SENT_STATES],
            ['order' => Types::INTEGER, 'sent_states' => ArrayParameterType::STRING],
        );

        $byShipment = [];
        foreach ($rows as $row) {
            if (is_numeric($row['shipment_id'])) {
                $byShipment[(int) $row['shipment_id']][] = $row;
            }
        }

        $points = [];
        foreach ($byShipment as $shipmentId => $shipmentRows) {
            $shown = $this->pointsOfShipment($shipmentRows);
            if ([] !== $shown) {
                $points[$shipmentId] = $shown;
            }
        }

        return $points;
    }

    /**
     * K5 for one shipment: the distinct points of its sent orders, or its checkout point while none was sent.
     *
     * @param non-empty-list<array<string, mixed>> $rows the shipment's rows, oldest sent order first
     *
     * @return list<CustomerPickupPoint>
     */
    private function pointsOfShipment(array $rows): array
    {
        $first = $rows[0];
        $logos = (bool) $first['carrier_logos_enabled'];
        $checkoutPoint = self::checkoutPoint($first);
        if (null === $first['sent_order']) {
            return null === $checkoutPoint ? [] : [new CustomerPickupPoint($checkoutPoint, (bool) $first['simulated'], $logos)];
        }

        $shown = [];
        foreach ($rows as $row) {
            $point = SentPointJson::decode($row['sent_point']);
            if (null === $point) {
                continue;
            }
            foreach ($shown as $earlier) {
                if ($earlier->point->isSamePointAs($point)) {
                    continue 2;
                }
            }
            $shown[] = new CustomerPickupPoint(
                $point,
                (bool) $row['sent_simulated'],
                $logos,
                null === $checkoutPoint || !$checkoutPoint->isSamePointAs($point),
            );
        }

        return $shown;
    }

    /**
     * The point frozen at checkout, or null when the shipment has none or the row is unreadable (K7).
     *
     * @param array<string, mixed> $row
     */
    private static function checkoutPoint(array $row): ?PickupPoint
    {
        if (null === $row['provider']) {
            return null;
        }
        $text = static fn (string $column): string => \is_string($row[$column] ?? null) ? $row[$column] : '';

        try {
            return new PickupPoint($text('provider'), $text('point_id'), $text('name'), $text('street'), $text('city'), $text('postcode'), $text('country_code'));
        } catch (InvalidPickupPointException) {
            return null;
        }
    }
}
