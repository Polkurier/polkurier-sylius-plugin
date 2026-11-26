<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.cover_address" resource (ADR-0011 P11a).
 *
 * @template T of CoverAddressInterface
 * @implements CoverAddressRepositoryInterface<T>
 *
 * @internal
 */
class CoverAddressRepository extends EntityRepository implements CoverAddressRepositoryInterface
{
    /**
     * Query of the admin grid; fetches the channel in the same query (no query per row).
     */
    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->addSelect('channel')
            ->innerJoin('o.channel', 'channel');
    }

    public function findOneByIdAndChannelCode(int $id, string $channelCode): ?CoverAddressInterface
    {
        /** @var T|null $address */
        $address = $this->createQueryBuilder('o')
            ->innerJoin('o.channel', 'channel')
            ->andWhere('o.id = :id')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('id', $id)
            ->setParameter('channelCode', $channelCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $address;
    }
}
