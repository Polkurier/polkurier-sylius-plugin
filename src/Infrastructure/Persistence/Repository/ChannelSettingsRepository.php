<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;
use Sylius\Component\Channel\Model\ChannelInterface;

/**
 * Doctrine repository of the "polkurier_sylius.channel_settings" resource.
 *
 * @template T of ChannelSettingsInterface
 * @implements ChannelSettingsRepositoryInterface<T>
 *
 * @internal
 */
class ChannelSettingsRepository extends EntityRepository implements ChannelSettingsRepositoryInterface
{
    public function findOneByChannelCode(string $channelCode): ?ChannelSettingsInterface
    {
        /** @var ChannelSettingsInterface|null $settings */
        $settings = $this->createQueryBuilder('o')
            ->addSelect('channel')
            ->innerJoin('o.channel', 'channel')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('channelCode', $channelCode)
            ->getQuery()
            ->getOneOrNullResult();

        return $settings;
    }

    /**
     * Query of the admin grid; fetches the channel in the same query (no query per row).
     */
    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->addSelect('channel')
            ->innerJoin('o.channel', 'channel');
    }

    public function findConfiguredChannels(): array
    {
        /** @var list<ChannelSettingsInterface> $settings */
        $settings = $this->createListQueryBuilder()
            ->orderBy('channel.name', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(array_map(
            static fn (ChannelSettingsInterface $item): ?ChannelInterface => $item->getChannel(),
            $settings,
        )));
    }
}
