<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\DBAL\Types\Types;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.sender" resource; the per-channel default queries
 * come from ChannelDefaultRepositoryTrait.
 *
 * @template T of SenderInterface
 * @implements SenderRepositoryInterface<T>
 *
 * @internal
 */
class SenderRepository extends EntityRepository implements SenderRepositoryInterface
{
    /** @use ChannelDefaultRepositoryTrait<T> */
    use ChannelDefaultRepositoryTrait;

    public function findOneByIdAndChannelCode(int $id, string $channelCode): ?SenderInterface
    {
        /** @var T|null $sender */
        $sender = $this->createQueryBuilder('o')
            ->innerJoin('o.channel', 'channel')
            ->andWhere('o.id = :id')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('id', $id)
            ->setParameter('channelCode', $channelCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $sender;
    }

    /**
     * Conditional UPDATE of the confirmation columns only; the version is not bumped (SEC-19), see the interface.
     */
    public function confirmPointIfUnchanged(int $id, string $provider, string $pointId, string $label, \DateTimeImmutable $confirmedAt, string $scope): bool
    {
        $affected = $this->getEntityManager()->createQueryBuilder()
            ->update($this->getEntityName(), 'o')
            ->set('o.pointLabel', ':label')
            ->set('o.pointConfirmedAt', ':confirmedAt')
            ->set('o.pointConfirmedScope', ':scope')
            ->andWhere('o.id = :id')
            ->andWhere('o.pointProvider = :provider')
            ->andWhere('o.pointId = :pointId')
            ->setParameter('label', $label)
            ->setParameter('scope', $scope)
            ->setParameter('confirmedAt', $confirmedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)
            ->setParameter('provider', $provider)
            ->setParameter('pointId', $pointId)
            ->getQuery()
            ->execute();

        return \is_int($affected) && $affected > 0;
    }

    /**
     * Conditional UPDATE of the point pair with its confirmation, bumping the version (SEC-19), see the interface.
     */
    public function storeConfirmedPoint(int $id, int $expectedVersion, string $provider, string $pointId, string $label, \DateTimeImmutable $confirmedAt, string $scope): bool
    {
        $affected = $this->getEntityManager()->createQueryBuilder()
            ->update($this->getEntityName(), 'o')
            ->set('o.pointProvider', ':provider')
            ->set('o.pointId', ':pointId')
            ->set('o.pointLabel', ':label')
            ->set('o.pointConfirmedAt', ':confirmedAt')
            ->set('o.pointConfirmedScope', ':scope')
            ->set('o.updatedAt', ':confirmedAt')
            ->set('o.version', 'o.version + 1')
            ->andWhere('o.id = :id')
            ->andWhere('o.version = :version')
            ->setParameter('provider', $provider)
            ->setParameter('pointId', $pointId)
            ->setParameter('label', $label)
            ->setParameter('scope', $scope)
            ->setParameter('confirmedAt', $confirmedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)
            ->setParameter('version', $expectedVersion)
            ->getQuery()
            ->execute();

        return \is_int($affected) && $affected > 0;
    }
}
