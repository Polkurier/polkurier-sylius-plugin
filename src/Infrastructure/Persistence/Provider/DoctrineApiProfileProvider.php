<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Api\InvalidApiProfileException;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;

/**
 * ApiProfileProvider backed by the polkurier_channel_settings table (ADR-0007).
 *
 * The only place where a stored token is decrypted: the plain token exists just inside the
 * ApiProfile handed to a transport adapter. Missing settings or an incomplete profile mean
 * MissingProfile (never a fallback to the other environment or a default URL); an undecryptable
 * token means CredentialsUnreadable; stored data rejected by ApiProfile means InvalidProfile.
 * Each call reads the database (one query), so a change saved in the admin panel applies to the
 * next call without any cache invalidation.
 *
 * @internal
 */
final class DoctrineApiProfileProvider implements ApiProfileProvider
{
    /**
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $repository
     */
    public function __construct(
        private readonly ChannelSettingsRepositoryInterface $repository,
        private readonly TokenCipher $tokenCipher,
    ) {
    }

    public function getActiveEnvironment(string $channelCode): ApiEnvironment
    {
        return $this->settings($channelCode)->getActiveEnvironment();
    }

    public function getProfile(string $channelCode, ApiEnvironment $environment): ApiProfile
    {
        $stored = $this->settings($channelCode)->getProfile($environment);
        $apiUrl = $stored->getApiUrl();
        $login = $stored->getLogin();
        $encryptedToken = $stored->getEncryptedToken();

        if (null === $apiUrl || null === $login || null === $encryptedToken) {
            throw self::problem(ConfigurationProblem::MissingProfile);
        }

        try {
            $token = $this->tokenCipher->decrypt($encryptedToken);
        } catch (TokenCipherException) {
            throw self::problem(ConfigurationProblem::CredentialsUnreadable);
        }

        try {
            return new ApiProfile($environment, $apiUrl, $login, $token);
        } catch (InvalidApiProfileException) {
            throw self::problem(ConfigurationProblem::InvalidProfile);
        }
    }

    private function settings(string $channelCode): ChannelSettingsInterface
    {
        return $this->repository->findOneByChannelCode($channelCode)
            ?? throw self::problem(ConfigurationProblem::MissingProfile);
    }

    private static function problem(ConfigurationProblem $problem): ConfigurationException
    {
        return new ConfigurationException(null, CorrelationId::generate(), $problem);
    }
}
