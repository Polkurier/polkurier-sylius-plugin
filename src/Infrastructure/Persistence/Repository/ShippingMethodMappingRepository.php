<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.shipping_method_mapping" resource.
 *
 * @template T of ShippingMethodMappingInterface
 * @implements ShippingMethodMappingRepositoryInterface<T>
 *
 * @internal
 */
class ShippingMethodMappingRepository extends EntityRepository implements ShippingMethodMappingRepositoryInterface
{
    public function findOneByChannelAndShippingMethodCodes(string $channelCode, string $shippingMethodCode): ?ShippingMethodMappingInterface
    {
        /** @var ShippingMethodMappingInterface|null $mapping */
        $mapping = $this->createQueryBuilder('o')
            ->addSelect('channel', 'shippingMethod')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.shippingMethod', 'shippingMethod')
            ->andWhere('channel.code = :channelCode')
            ->andWhere('shippingMethod.code = :shippingMethodCode')
            ->setParameter('channelCode', $channelCode)
            ->setParameter('shippingMethodCode', $shippingMethodCode)
            ->getQuery()
            ->getOneOrNullResult();

        return $mapping;
    }

    public function findPointResolutionsByChannelCode(string $channelCode): array
    {
        /** @var list<array{methodCode: string|null, serviceCode: string|null, requiresPoint: bool|int|string}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('shippingMethod.code AS methodCode', 'o.serviceCode AS serviceCode', 'o.requiresPoint AS requiresPoint')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.shippingMethod', 'shippingMethod')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('channelCode', $channelCode)
            ->getQuery()
            ->getArrayResult();

        $resolutions = [];
        foreach ($rows as $row) {
            if (null !== $row['methodCode']) {
                $resolutions[$row['methodCode']] = [
                    'service_code' => $row['serviceCode'],
                    'requires_point' => !in_array($row['requiresPoint'], [false, 0, '0'], true),
                ];
            }
        }

        return $resolutions;
    }

    public function findServiceByChannelAndShippingMethodCodes(string $channelCode, string $shippingMethodCode): ?array
    {
        /** @var array{code: string|null, name: string|null, requires_point: bool|int|string}|null $row */
        $row = $this->createQueryBuilder('o')
            ->select('o.serviceCode AS code', 'o.serviceName AS name', 'o.requiresPoint AS requires_point')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.shippingMethod', 'shippingMethod')
            ->andWhere('channel.code = :channelCode')
            ->andWhere('shippingMethod.code = :shippingMethodCode')
            ->setParameter('channelCode', $channelCode)
            ->setParameter('shippingMethodCode', $shippingMethodCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $row || null === $row['code'] ? null : [
            'code' => $row['code'],
            'name' => $row['name'],
            // Anything but an explicit false reads as "needs a point" (fail-closed).
            'requires_point' => !in_array($row['requires_point'], [false, 0, '0'], true),
        ];
    }

    /**
     * Query of the admin grid; fetches channel and shipping method in the same query (no query per row).
     */
    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->addSelect('channel', 'shippingMethod')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.shippingMethod', 'shippingMethod');
    }

    public function findDetachedMappingIds(): array
    {
        /** @var list<array{id: int|string}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('o.id')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.shippingMethod', 'shippingMethod')
            ->andWhere('channel NOT MEMBER OF shippingMethod.channels')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function findDistinctServices(): array
    {
        /** @var list<array{serviceCode: string, serviceName: string|null}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('DISTINCT o.serviceCode AS serviceCode', 'o.serviceName AS serviceName')
            ->andWhere('o.serviceCode IS NOT NULL')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => ['code' => (string) $row['serviceCode'], 'name' => $row['serviceName']],
            $rows,
        );
    }

    public function findCarrierLogoServiceCodesByChannelCode(string $channelCode): array
    {
        /** @var list<array{methodCode: string|null, serviceCode: string|null}> $rows */
        $rows = $this->createQueryBuilder('o')
            ->select('shippingMethod.code AS methodCode', 'o.serviceCode AS serviceCode')
            ->innerJoin('o.channel', 'channel')
            ->innerJoin('o.shippingMethod', 'shippingMethod')
            // No shipping defaults row means the built-in values, which leave the logos off.
            ->innerJoin(ChannelShippingDefaultsInterface::class, 'defaults', 'WITH', 'defaults.channel = channel AND defaults.carrierLogosEnabled = true')
            ->andWhere('channel.code = :channelCode')
            ->andWhere('o.serviceCode IS NOT NULL')
            ->setParameter('channelCode', $channelCode)
            ->getQuery()
            ->getArrayResult();

        $codes = [];
        foreach ($rows as $row) {
            if (null !== $row['methodCode'] && null !== $row['serviceCode']) {
                $codes[$row['methodCode']] = $row['serviceCode'];
            }
        }

        return $codes;
    }
}
