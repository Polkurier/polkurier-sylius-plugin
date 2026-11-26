<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethodInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.cod_payment_method" resource.
 *
 * @template T of CodPaymentMethodInterface
 * @implements CodPaymentMethodRepositoryInterface<T>
 *
 * @internal
 */
class CodPaymentMethodRepository extends EntityRepository implements CodPaymentMethodRepositoryInterface
{
    public function existsForChannelAndPaymentMethodCodes(string $channelCode, string $paymentMethodCode): bool
    {
        return [] !== $this->createQueryBuilder('o')
            ->select('1')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.paymentMethod', 'paymentMethod')
            ->andWhere('channel.code = :channelCode')
            ->andWhere('paymentMethod.code = :paymentMethodCode')
            ->setParameter('channelCode', $channelCode)
            ->setParameter('paymentMethodCode', $paymentMethodCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Query of the admin grid; fetches channel and payment method in the same query (no query per row).
     */
    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->addSelect('channel', 'paymentMethod')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.paymentMethod', 'paymentMethod');
    }
}
