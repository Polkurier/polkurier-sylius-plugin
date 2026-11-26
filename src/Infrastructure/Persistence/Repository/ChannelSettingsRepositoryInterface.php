<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of channel settings for the API profile provider and the admin panel.
 *
 * @template T of ChannelSettingsInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface ChannelSettingsRepositoryInterface extends RepositoryInterface
{
    /**
     * Settings of the channel with the given code, loaded in a single query.
     *
     * @return ChannelSettingsInterface|null null when the channel has no Polkurier settings
     *                                       (or does not exist)
     */
    public function findOneByChannelCode(string $channelCode): ?ChannelSettingsInterface;

    /**
     * Channels that have Polkurier settings, ordered by name, loaded in a single query.
     *
     * @return list<ChannelInterface>
     */
    public function findConfiguredChannels(): array;
}
