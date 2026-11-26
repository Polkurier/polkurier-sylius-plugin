<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.bank_account" resource; the per-channel default queries
 * come from ChannelDefaultRepositoryTrait.
 *
 * @template T of BankAccountInterface
 * @implements BankAccountRepositoryInterface<T>
 *
 * @internal
 */
class BankAccountRepository extends EntityRepository implements BankAccountRepositoryInterface
{
    /** @use ChannelDefaultRepositoryTrait<T> */
    use ChannelDefaultRepositoryTrait;

    public function findOneByIdAndChannelCode(int $id, string $channelCode): ?BankAccountInterface
    {
        /** @var T|null $account */
        $account = $this->createQueryBuilder('o')
            ->innerJoin('o.channel', 'channel')
            ->andWhere('o.id = :id')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('id', $id)
            ->setParameter('channelCode', $channelCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $account;
    }
}
