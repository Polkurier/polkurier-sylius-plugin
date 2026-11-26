<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\DBAL\LockMode;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPointNotChangeableException;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * Doctrine repository of the "polkurier_sylius.shipment_pickup_point" resource.
 *
 * @template T of ShipmentPickupPointInterface
 * @implements ShipmentPickupPointRepositoryInterface<T>
 *
 * @internal
 */
class ShipmentPickupPointRepository extends EntityRepository implements ShipmentPickupPointRepositoryInterface
{
    public function findOneByShipment(ShipmentInterface $shipment): ?ShipmentPickupPointInterface
    {
        /** @var ShipmentPickupPointInterface|null $row */
        $row = $this->createQueryBuilder('o')
            ->andWhere('o.shipment = :shipment')
            ->setParameter('shipment', $shipment)
            ->getQuery()
            ->getOneOrNullResult();

        return $row;
    }

    public function findByOrder(OrderInterface $order): array
    {
        if (null === $order->getId()) {
            return [];
        }

        /** @var list<ShipmentPickupPointInterface> $rows */
        $rows = $this->createQueryBuilder('o')
            ->addSelect('shipment')
            ->innerJoin('o.shipment', 'shipment')
            ->andWhere('shipment.order = :order')
            ->setParameter('order', $order)
            ->getQuery()
            ->getResult();

        $byShipment = [];
        foreach ($rows as $row) {
            $byShipment[(int) $row->getShipment()?->getId()] = $row;
        }

        return $byShipment;
    }

    public function saveForCartShipment(
        ShipmentInterface $shipment,
        PickupPoint $point,
        ApiEnvironment $environment,
        bool $simulated,
        \DateTimeImmutable $verifiedAt,
    ): ShipmentPickupPointInterface {
        $entityManager = $this->getEntityManager();
        $connection = $entityManager->getConnection();

        // Not EntityManager::wrapInTransaction(): it closes the entity manager on any exception, and a
        // refused change is an expected outcome the rest of the request must survive.
        $connection->beginTransaction();

        try {
            $this->lockCartOfShipment($shipment);

            /** @var ShipmentPickupPointInterface|null $row */
            $row = $this->createQueryBuilder('o')
                ->andWhere('o.shipment = :shipment')
                ->setParameter('shipment', $shipment)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();

            if (null === $row) {
                $row = $this->createRow();
                $row->setShipment($shipment);
                $entityManager->persist($row);
            }
            $row->choose($point, $environment, $simulated, $verifiedAt);

            $entityManager->flush();
            $connection->commit();
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $failure;
        }

        return $row;
    }

    /**
     * Locks the shipment and its order rows until the transaction ends and checks, on the locked
     * (current, not snapshot) data, that the order is still a cart.
     *
     * @throws PickupPointNotChangeableException
     */
    private function lockCartOfShipment(ShipmentInterface $shipment): void
    {
        $shipmentId = $shipment->getId();
        if (null === $shipmentId) {
            throw PickupPointNotChangeableException::shipmentNotFound();
        }

        $entityManager = $this->getEntityManager();
        $shipmentMetadata = $entityManager->getClassMetadata($shipment::class);
        $orderMetadata = $entityManager->getClassMetadata($shipmentMetadata->getAssociationTargetClass('order'));

        $state = $entityManager->getConnection()->createQueryBuilder()
            ->select('o.' . $orderMetadata->getColumnName('state'))
            ->from($orderMetadata->getTableName(), 'o')
            ->innerJoin('o', $shipmentMetadata->getTableName(), 's', sprintf('s.%s = o.%s', $shipmentMetadata->getSingleAssociationJoinColumnName('order'), $orderMetadata->getSingleIdentifierColumnName()))
            ->where(sprintf('s.%s = :shipment', $shipmentMetadata->getSingleIdentifierColumnName()))
            ->setParameter('shipment', $shipmentId)
            ->forUpdate()
            ->fetchOne();

        if (false === $state) {
            throw PickupPointNotChangeableException::shipmentNotFound();
        }
        if (OrderInterface::STATE_CART !== $state) {
            throw PickupPointNotChangeableException::orderNotInCart();
        }
    }

    private function createRow(): ShipmentPickupPointInterface
    {
        $class = $this->getClassName();
        $row = new $class();
        if (!$row instanceof ShipmentPickupPointInterface) {
            throw new \LogicException(sprintf('The shipment pickup point model %s must implement %s.', $class, ShipmentPickupPointInterface::class));
        }

        return $row;
    }
}
