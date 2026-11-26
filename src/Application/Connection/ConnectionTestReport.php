<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Connection;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Sanitized outcome of TestConnection, ready for the admin panel.
 *
 * Holds only structured data (step, category, problem, correlation id), never API texts,
 * credentials or exceptions, so it can be rendered or logged as is.
 *
 * @internal
 */
final class ConnectionTestReport
{
    private function __construct(
        public readonly string $channelCode,
        public readonly ApiEnvironment $environment,
        public readonly string $correlationId,
        public readonly ?ConnectionTestStep $failedStep,
        public readonly ?ApiErrorCategory $errorCategory,
        public readonly ?ConfigurationProblem $configurationProblem,
        public readonly bool $simulated,
        public readonly ?\DateTimeImmutable $serverTime,
    ) {
    }

    /**
     * Both checks passed.
     *
     * @param bool $simulated true when the mock transport answered and no API was contacted
     */
    public static function success(
        string $channelCode,
        ApiEnvironment $environment,
        string $correlationId,
        bool $simulated,
        ?\DateTimeImmutable $serverTime,
    ): self {
        return new self($channelCode, $environment, $correlationId, null, null, null, $simulated, $serverTime);
    }

    /**
     * A step failed; later steps were not attempted.
     *
     * @param ConfigurationProblem|null $configurationProblem set for configuration failures only
     */
    public static function failure(
        string $channelCode,
        ApiEnvironment $environment,
        string $correlationId,
        ConnectionTestStep $failedStep,
        ApiErrorCategory $errorCategory,
        ?ConfigurationProblem $configurationProblem,
    ): self {
        return new self($channelCode, $environment, $correlationId, $failedStep, $errorCategory, $configurationProblem, false, null);
    }

    public function isSuccessful(): bool
    {
        return null === $this->failedStep;
    }

    /**
     * Translation key (domain "messages") of the message shown to the merchant: the specific
     * configuration problem when known, otherwise the error category, or the success message.
     */
    public function translationKey(): string
    {
        if ($this->isSuccessful()) {
            return 'polkurier_sylius.connection_test.' . ($this->simulated ? 'success_simulated' : 'success');
        }

        return $this->configurationProblem?->translationKey()
            ?? ($this->errorCategory ?? ApiErrorCategory::Unknown)->translationKey();
    }
}
