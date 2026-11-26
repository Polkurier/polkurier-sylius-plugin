<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.polkurier_shipment" resource.
 *
 * @template T of PolkurierShipmentInterface
 * @implements PolkurierShipmentRepositoryInterface<T>
 *
 * @internal
 */
class PolkurierShipmentRepository extends EntityRepository implements PolkurierShipmentRepositoryInterface
{
    public function findActiveByShipmentId(int $shipmentId): ?PolkurierShipmentInterface
    {
        /** @var T|null $row */
        $row = $this->createQueryBuilder('o')
            ->andWhere('IDENTITY(o.shipment) = :shipment')
            ->andWhere('o.activeMarker = true')
            ->setParameter('shipment', $shipmentId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    public function createListQueryBuilder(): QueryBuilder
    {
        // Left joins keep polkurier_shipment the driving table (state / primary key order use their indexes).
        return $this->createQueryBuilder('o')
            ->select('PARTIAL o.{id, shipment, state, environment, orderNumber, externalOrderId, waybills, polkurierStatusCode, statusCheckedAt, statusNextCheckAt, simulated, createdAt, updatedAt}')
            ->addSelect(self::ALIAS_SHIPMENT, self::ALIAS_ORDER, self::ALIAS_CHANNEL)
            ->leftJoin('o.shipment', self::ALIAS_SHIPMENT)
            ->leftJoin(self::ALIAS_SHIPMENT . '.order', self::ALIAS_ORDER)
            ->leftJoin(self::ALIAS_ORDER . '.channel', self::ALIAS_CHANNEL);
    }
}
