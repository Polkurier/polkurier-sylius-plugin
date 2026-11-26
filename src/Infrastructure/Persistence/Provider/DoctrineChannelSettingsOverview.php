<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Doctor\ChannelSettingsOverview;
use Polkurier\SyliusPlugin\Application\Doctor\ChannelSettingsRow;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;

/**
 * ChannelSettingsOverview read with one query over the channel settings and their channels.
 *
 * Infrastructure adapter of the diagnostics (R9 S6): hydrates the settings (a handful of rows, one per channel) and
 * exposes only the channel code, the active environment, whether the active profile is complete and its API host.
 * The token ciphertext is never decrypted and no URL, login or ciphertext is passed on.
 *
 * @internal
 */
final class DoctrineChannelSettingsOverview implements ChannelSettingsOverview
{
    /**
     * @param class-string<ChannelSettingsInterface> $settingsClass resolved `polkurier_sylius.model.channel_settings.class`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $settingsClass,
    ) {
    }

    public function all(): array
    {
        /** @var list<ChannelSettingsInterface> $settings */
        $settings = $this->entityManager->createQueryBuilder()
            ->select('settings', 'channel')
            ->from($this->settingsClass, 'settings')
            ->innerJoin('settings.channel', 'channel')
            ->orderBy('channel.code')
            ->getQuery()
            ->getResult();

        $rows = [];
        foreach ($settings as $item) {
            $channel = $item->getChannel();
            if (null === $channel) {
                continue;
            }
            $environment = $item->getActiveEnvironment();
            $profile = $item->getProfile($environment);
            $url = $profile->getApiUrl();
            $rows[] = new ChannelSettingsRow(
                (string) $channel->getCode(),
                $environment,
                $profile->isComplete(),
                null === $url ? null : ApiUrl::hostOf($url),
            );
        }

        return $rows;
    }
}
