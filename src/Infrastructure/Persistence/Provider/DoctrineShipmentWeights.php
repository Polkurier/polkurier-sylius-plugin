<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Port\Result\WeightSummary;
use Polkurier\SyliusPlugin\Application\Port\ShipmentWeights;

/**
 * ShipmentWeights computed by one DQL aggregate over the order item units of a shipment.
 *
 * Infrastructure adapter of the shipment draft (ADR-0011 decision 8): the units are joined to their
 * order item and variant (LEFT JOIN, so a unit whose variant was deleted counts as weightless) and
 * counted in the database; no unit or variant is hydrated. The unit class comes from the Sylius
 * resource configuration (`sylius.model.order_item_unit.class`), not from a hard-coded class.
 *
 * @internal
 */
final class DoctrineShipmentWeights implements ShipmentWeights
{
    /**
     * @param class-string $orderItemUnitClass resolved `sylius.model.order_item_unit.class`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $orderItemUnitClass,
    ) {
    }

    public function summarize(int $shipmentId): WeightSummary
    {
        /** @var array{units: int|string|null, missing: int|string|null, total: float|int|string|null} $row */
        $row = $this->entityManager->createQueryBuilder()
            ->select('COUNT(unit.id) AS units')
            ->addSelect('SUM(CASE WHEN variant.weight IS NULL OR variant.weight <= 0 THEN 1 ELSE 0 END) AS missing')
            ->addSelect('SUM(CASE WHEN variant.weight > 0 THEN variant.weight ELSE 0 END) AS total')
            ->from($this->orderItemUnitClass, 'unit')
            ->leftJoin('unit.orderItem', 'item')
            ->leftJoin('item.variant', 'variant')
            ->where('IDENTITY(unit.shipment) = :shipment')
            ->setParameter('shipment', $shipmentId)
            ->getQuery()
            ->getSingleResult();

        return new WeightSummary((int) $row['units'], (int) $row['missing'], (float) $row['total']);
    }
}
