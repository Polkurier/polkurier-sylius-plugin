<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Source of per-channel Polkurier connection settings.
 *
 * Each channel owns two independent profiles (sandbox and production) and one explicitly chosen
 * active environment. Implementations must never substitute one environment's profile for the
 * other and never return another channel's profile. The production implementation is
 * DoctrineApiProfileProvider (ADR-0007); tests verify every implementation with
 * ApiProfileProviderContractTests.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ApiProfileProvider
{
    /**
     * Environment new shipments of the channel are created in.
     *
     * @throws ConfigurationException when the channel has no Polkurier configuration
     */
    public function getActiveEnvironment(string $channelCode): ApiEnvironment;

    /**
     * Profile of the channel for exactly the given environment.
     *
     * Existing shipments pass the environment recorded on them, so they keep using the account
     * that created them even after the active environment changes.
     *
     * @throws ConfigurationException when that profile is not configured (no fallback), its token
     *                                 cannot be decrypted or its stored data is invalid
     */
    public function getProfile(string $channelCode, ApiEnvironment $environment): ApiProfile;
}
