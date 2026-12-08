<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent Polkurier configuration of a Sylius channel (table polkurier_channel_settings).
 *
 * One row per channel, bound by foreign key (not by channel code) and removed together with the
 * channel, so a new channel reusing a deleted channel's code never inherits its tokens. New
 * settings always start in the sandbox environment; switching to production is an explicit admin
 * decision. Read by DoctrineApiProfileProvider, written by the admin panel; tokens are stored
 * only as ciphertext (see StoredApiProfile). The version (OptimisticLockVersionTrait) is a Doctrine optimistic lock (SEC-07): the
 * admin form posts the version it was opened with, so a save based on values another administrator
 * has meanwhile changed fails instead of silently overwriting them.
 *
 * @internal
 */
class ChannelSettings implements ChannelSettingsInterface
{
    use OptimisticLockVersionTrait;
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private ApiEnvironment $activeEnvironment = ApiEnvironment::Sandbox;

    private StoredApiProfile $sandboxProfile;

    private StoredApiProfile $productionProfile;

    public function __construct()
    {
        $this->sandboxProfile = new StoredApiProfile();
        $this->productionProfile = new StoredApiProfile();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannel(): ?ChannelInterface
    {
        return $this->channel;
    }

    public function setChannel(ChannelInterface $channel): void
    {
        if (null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('Polkurier settings cannot be moved to another channel.');
        }

        $this->channel = $channel;
    }

    public function getActiveEnvironment(): ApiEnvironment
    {
        return $this->activeEnvironment;
    }

    public function setActiveEnvironment(ApiEnvironment $environment): void
    {
        $this->activeEnvironment = $environment;
    }

    public function getSandboxProfile(): StoredApiProfile
    {
        return $this->sandboxProfile;
    }

    public function getProductionProfile(): StoredApiProfile
    {
        return $this->productionProfile;
    }

    public function getProfile(ApiEnvironment $environment): StoredApiProfile
    {
        return match ($environment) {
            ApiEnvironment::Sandbox => $this->sandboxProfile,
            ApiEnvironment::Production => $this->productionProfile,
        };
    }
}
