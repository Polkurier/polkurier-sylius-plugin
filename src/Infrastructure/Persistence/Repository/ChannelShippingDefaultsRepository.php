<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.shipping_defaults" resource.
 *
 * @template T of ChannelShippingDefaultsInterface
 * @implements ChannelShippingDefaultsRepositoryInterface<T>
 *
 * @internal
 */
class ChannelShippingDefaultsRepository extends EntityRepository implements ChannelShippingDefaultsRepositoryInterface
{
    public function findValuesByChannelCode(string $channelCode): ?array
    {
        /** @var array{weightUnit: string, descriptionTemplate: string|null, insuranceMode: string, insuranceAmountMinor: int|string|null, coverAddressId: int|string|null, defaultServices: string|null, codSettlement: string|null, codReturn: string|null}|null $row */
        $row = $this->createQueryBuilder('o')
            // CAST keeps the enum columns raw, so an unknown stored value reaches the adapter's fallback instead of
            // throwing during hydration. Sylius' CAST function turns `text` into `char` on MySQL; `text` stays valid on
            // PostgreSQL, where `char` alone would mean char(1) and cut the values (R10).
            ->select(
                'CAST(o.weightUnit AS text) AS weightUnit',
                'o.descriptionTemplate AS descriptionTemplate',
                'CAST(o.insuranceMode AS text) AS insuranceMode',
                'o.insuranceAmountMinor AS insuranceAmountMinor',
                // Raw codes (NULL = built-in), so an unknown stored value falls back per field in the adapter.
                'CAST(o.codSettlement AS text) AS codSettlement',
                'CAST(o.codReturn AS text) AS codReturn',
                'IDENTITY(o.coverAddress) AS coverAddressId',
                // Raw JSON text, so a garbled stored value reaches the adapter's fallback instead of throwing in the json type.
                'CAST(o.defaultServices AS text) AS defaultServices',
            )
            ->innerJoin('o.channel', 'channel')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('channelCode', $channelCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (null === $row) {
            return null;
        }

        return [
            'weight_unit' => (string) $row['weightUnit'],
            'description_template' => (string) $row['descriptionTemplate'],
            'insurance_mode' => (string) $row['insuranceMode'],
            'insurance_amount_minor' => null === $row['insuranceAmountMinor'] ? null : (int) $row['insuranceAmountMinor'],
            'cover_address_id' => null === $row['coverAddressId'] ? null : (int) $row['coverAddressId'],
            'cod_settlement' => null === $row['codSettlement'] ? null : (string) $row['codSettlement'],
            'cod_return' => null === $row['codReturn'] ? null : (string) $row['codReturn'],
            'default_services' => null === $row['defaultServices'] ? null : (string) $row['defaultServices'],
        ];
    }

    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->addSelect('channel')
            ->innerJoin('o.channel', 'channel');
    }
}
