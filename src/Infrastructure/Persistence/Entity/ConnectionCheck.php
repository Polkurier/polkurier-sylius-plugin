<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

/**
 * Doctrine entity of polkurier_connection_check (R9 S8, ADR-0018 D4/D6): the last connection test of one channel
 * settings row and environment.
 *
 * Persistence layer. Mapped for the schema (unique key, foreign key) and for read access only; rows are written by
 * DoctrineConnectionCheckStore through DBAL. Holds the sanitized outcome, the API host and a one-way fingerprint of
 * the tested profile, never the login or the token. It is not a Sylius resource.
 *
 * @internal
 */
class ConnectionCheck
{
    private ?int $id = null;

    private ?ChannelSettingsInterface $channelSettings = null;

    private string $environment = '';

    private bool $successful = false;

    private ?string $failedStep = null;

    private ?string $errorCategory = null;

    private ?string $configurationProblem = null;

    private bool $simulated = false;

    private string $correlationId = '';

    private ?string $host = null;

    private string $profileFingerprint = '';

    private ?\DateTimeImmutable $checkedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannelSettings(): ?ChannelSettingsInterface
    {
        return $this->channelSettings;
    }

    public function getEnvironment(): string
    {
        return $this->environment;
    }

    public function isSuccessful(): bool
    {
        return $this->successful;
    }

    public function getFailedStep(): ?string
    {
        return $this->failedStep;
    }

    public function getErrorCategory(): ?string
    {
        return $this->errorCategory;
    }

    public function getConfigurationProblem(): ?string
    {
        return $this->configurationProblem;
    }

    public function isSimulated(): bool
    {
        return $this->simulated;
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }

    public function getHost(): ?string
    {
        return $this->host;
    }

    public function getProfileFingerprint(): string
    {
        return $this->profileFingerprint;
    }

    public function getCheckedAt(): ?\DateTimeImmutable
    {
        return $this->checkedAt;
    }
}
