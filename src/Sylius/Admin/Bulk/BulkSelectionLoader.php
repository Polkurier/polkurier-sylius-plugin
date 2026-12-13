<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Bulk\BulkLiveOrder;
use Polkurier\SyliusPlugin\Application\Port\BulkSelectionReader;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * Loads the selection of the bulk shipping page (ADR-0028 W5, K3) with a constant number of queries, whatever the
 * number of selected orders.
 *
 * Sylius adapter between the bulk admin actions and Doctrine: one DQL query fetch-joins the orders with their channel,
 * shipments, shipping methods, shipping address, customer (with its shop user) and payments (everything the draft
 * source reads; Doctrine adds its own constant batch loads of the channel's locale and currency), and one
 * query of BulkSelectionReader reads the live Polkurier rows of all those shipments. In labels mode (ids are
 * `polkurier_shipment` row ids from the Zlecenia list) one more query maps the rows to their shipments. Ids are
 * normalized (positive integers, duplicates dropped) and capped at `bulk.max_shipments` before anything is loaded;
 * a selection over the cap is refused without loading. Never calls the API and never writes.
 *
 * @internal
 */
final class BulkSelectionLoader
{
    /**
     * @param class-string<OrderInterface>    $orderClass    `sylius.model.order.class`
     * @param class-string<ShipmentInterface> $shipmentClass `sylius.model.shipment.class`
     * @param int                             $maxShipments  `polkurier_sylius.bulk.max_shipments`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BulkSelectionReader $reader,
        private readonly string $orderClass,
        private readonly string $shipmentClass,
        private readonly int $maxShipments,
    ) {
    }

    /**
     * Normalizes raw ids from a query string or form: positive integers only, each once, in the given order.
     *
     * @param mixed $raw `ids[]` as Symfony parsed it (anything else gives an empty list)
     *
     * @return list<int>
     */
    public static function normalizeIds(mixed $raw): array
    {
        if (!\is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $value) {
            if (\is_string($value) && 1 === preg_match('/^[1-9]\d{0,18}\z/', $value)) {
                $value = (int) $value;
            }
            if (\is_int($value) && $value > 0) {
                $ids[$value] = $value;
            }
        }

        return array_values($ids);
    }

    /**
     * The selection behind the given ids.
     *
     * @param list<int> $ids    normalized ids (see normalizeIds())
     * @param string    $source BulkSelection::SOURCE_SHIPMENTS for row ids of the Zlecenia list; anything else means order ids
     *
     * @return BulkSelection the loaded shipments, or a refusal when nothing (or too much) was selected
     */
    public function load(array $ids, string $source): BulkSelection
    {
        $source = BulkSelection::SOURCE_SHIPMENTS === $source ? BulkSelection::SOURCE_SHIPMENTS : BulkSelection::SOURCE_ORDERS;
        if ([] === $ids) {
            return new BulkSelection([], $source, [], BulkSelection::REFUSAL_EMPTY, $this->maxShipments);
        }
        if (\count($ids) > $this->maxShipments) {
            return new BulkSelection($ids, $source, [], BulkSelection::REFUSAL_TOO_MANY, $this->maxShipments);
        }

        $shipments = BulkSelection::SOURCE_SHIPMENTS === $source ? $this->ofRows($ids) : $this->ofOrders($ids);
        if (\count($shipments) > $this->maxShipments) {
            return new BulkSelection($ids, $source, [], BulkSelection::REFUSAL_TOO_MANY, $this->maxShipments);
        }
        if ([] === $shipments) {
            return new BulkSelection($ids, $source, [], BulkSelection::REFUSAL_EMPTY, $this->maxShipments);
        }

        return new BulkSelection($ids, $source, $shipments, null, $this->maxShipments);
    }

    /**
     * Shipments of the given ids with their channel code and Sylius order number, for the combined labels POST, whose
     * channel is resolved here and never taken from the form (invariant 6). One query; unknown ids are absent.
     *
     * @param list<int> $shipmentIds Sylius shipment ids
     *
     * @return array<int, array{channel: string, order: string}> shipment id => channel code and order number
     */
    public function channelsOf(array $shipmentIds): array
    {
        if ([] === $shipmentIds) {
            return [];
        }

        $rows = $this->entityManager->createQuery(
            'SELECT s.id AS shipment_id, c.code AS channel_code, o.number AS order_number FROM ' . $this->shipmentClass . ' s'
            . ' INNER JOIN s.order o INNER JOIN o.channel c WHERE s.id IN (:ids)',
        )->setParameter('ids', $shipmentIds)->getArrayResult();

        $channels = [];
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            if (\is_int($row['shipment_id'] ?? null) && \is_string($row['channel_code'] ?? null) && '' !== $row['channel_code']) {
                $channels[$row['shipment_id']] = ['channel' => $row['channel_code'], 'order' => \is_string($row['order_number'] ?? null) ? $row['order_number'] : ''];
            }
        }

        return $channels;
    }

    /**
     * @param list<int> $orderIds
     *
     * @return list<BulkSelectedShipment>
     */
    private function ofOrders(array $orderIds): array
    {
        /** @var list<OrderInterface> $orders */
        $orders = $this->entityManager->createQuery(
            'SELECT o, c, s, m, a, cu, u, p, pm FROM ' . $this->orderClass . ' o'
            . ' INNER JOIN o.channel c'
            . ' INNER JOIN o.shipments s'
            . ' LEFT JOIN s.method m'
            . ' LEFT JOIN o.shippingAddress a'
            . ' LEFT JOIN o.customer cu'
            // The customer's shop user is the inverse side of a one-to-one, which Doctrine would load row by row.
            . ' LEFT JOIN cu.user u'
            . ' LEFT JOIN o.payments p'
            . ' LEFT JOIN p.method pm'
            . ' WHERE o.id IN (:ids) AND o.state <> :cart',
        )->setParameter('ids', $orderIds)->setParameter('cart', OrderInterface::STATE_CART)->getResult();

        $position = array_flip($orderIds);
        usort($orders, static fn (OrderInterface $a, OrderInterface $b): int => ($position[$a->getId()] ?? 0) <=> ($position[$b->getId()] ?? 0));

        $shipments = [];
        foreach ($orders as $order) {
            $ofOrder = [];
            foreach ($order->getShipments() as $shipment) {
                if ($shipment instanceof ShipmentInterface && \is_int($shipment->getId())) {
                    $ofOrder[$shipment->getId()] = $shipment;
                }
            }
            ksort($ofOrder);
            array_push($shipments, ...array_values($ofOrder));
            if (\count($shipments) > $this->maxShipments) {
                break;
            }
        }

        return $this->withOrders($shipments, null);
    }

    /**
     * @param list<int> $rowIds
     *
     * @return list<BulkSelectedShipment>
     */
    private function ofRows(array $rowIds): array
    {
        $rowShipments = $this->reader->shipmentsOfRows($rowIds);
        /** @var array<int, list<int>> $rowsByShipment */
        $rowsByShipment = [];
        foreach ($rowIds as $rowId) {
            if (isset($rowShipments[$rowId])) {
                $rowsByShipment[$rowShipments[$rowId]][] = $rowId;
            }
        }
        if ([] === $rowsByShipment) {
            return [];
        }

        /** @var list<ShipmentInterface> $loaded */
        $loaded = $this->entityManager->createQuery(
            'SELECT s, o, c FROM ' . $this->shipmentClass . ' s INNER JOIN s.order o INNER JOIN o.channel c WHERE s.id IN (:ids)',
        )->setParameter('ids', array_keys($rowsByShipment))->getResult();

        $byId = [];
        foreach ($loaded as $shipment) {
            if (\is_int($shipment->getId())) {
                $byId[$shipment->getId()] = $shipment;
            }
        }
        $shipments = [];
        foreach (array_keys($rowsByShipment) as $shipmentId) {
            if (isset($byId[$shipmentId])) {
                $shipments[] = $byId[$shipmentId];
            }
        }

        return $this->withOrders($shipments, $rowsByShipment);
    }

    /**
     * Adds the live Polkurier rows (one query for all shipments) and drops shipments without an order or channel.
     *
     * @param list<ShipmentInterface>    $shipments
     * @param array<int, list<int>>|null $rowsByShipment labels mode: ticked row ids per shipment
     *
     * @return list<BulkSelectedShipment>
     */
    private function withOrders(array $shipments, ?array $rowsByShipment): array
    {
        $ids = array_values(array_filter(array_map(static fn (ShipmentInterface $shipment): ?int => $shipment->getId(), $shipments), 'is_int'));
        /** @var array<int, list<BulkLiveOrder>> $ordersByShipment */
        $ordersByShipment = [];
        foreach ($this->reader->liveOrdersOf($ids) as $order) {
            $ordersByShipment[$order->shipmentId][] = $order;
        }

        $selected = [];
        foreach ($shipments as $shipment) {
            $id = $shipment->getId();
            $order = $shipment->getOrder();
            $channelCode = $order?->getChannel()?->getCode();
            if (!\is_int($id) || !$order instanceof OrderInterface || !\is_int($order->getId()) || null === $channelCode || '' === $channelCode) {
                continue;
            }

            $live = $ordersByShipment[$id] ?? [];
            $activeState = null;
            $detached = 0;
            foreach ($live as $row) {
                if ($row->active) {
                    $activeState = $row->state;
                } else {
                    ++$detached;
                }
            }
            usort($live, static fn (BulkLiveOrder $a, BulkLiveOrder $b): int => [$b->active, $a->rowId] <=> [$a->active, $b->rowId]);

            $selected[] = new BulkSelectedShipment(
                $shipment,
                $id,
                $order->getId(),
                $order->getNumber() ?? '',
                $channelCode,
                $activeState,
                $detached,
                $live,
                null === $rowsByShipment ? null : ($rowsByShipment[$id] ?? []),
            );
        }

        return $selected;
    }
}
