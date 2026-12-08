<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Polkurier settings of one Sylius channel (ADR-0007): active environment and one stored profile
 * per environment. Registered as the Sylius resource "polkurier_sylius.channel_settings".
 * Versioned (Doctrine optimistic lock): a write based on an outdated version is refused (SEC-07).
 *
 * @internal
 */
interface ChannelSettingsInterface extends ResourceInterface, TimestampableInterface, VersionedInterface
{
    public function getChannel(): ?ChannelInterface;

    /**
     * Assigns the channel the settings belong to.
     *
     * @throws \LogicException when the settings already belong to another channel; settings are
     *                         never moved between channels, so tokens cannot change owner
     */
    public function setChannel(ChannelInterface $channel): void;

    public function getActiveEnvironment(): ApiEnvironment;

    public function setActiveEnvironment(ApiEnvironment $environment): void;

    public function getSandboxProfile(): StoredApiProfile;

    public function getProductionProfile(): StoredApiProfile;

    /** Stored profile of exactly the given environment. */
    public function getProfile(ApiEnvironment $environment): StoredApiProfile;
}
