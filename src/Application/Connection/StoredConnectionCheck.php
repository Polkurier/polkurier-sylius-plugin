<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Connection;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * The last saved result of the connection test of one channel and environment (ADR-0018 D4, D6).
 *
 * Application-layer read model returned by ConnectionCheckStore::last(); the dashboard card, the channel settings
 * view and the soft warning when switching to production read it. A state, not a log: structured data only
 * (step, category, problem, correlation id, non-secret API host), never API texts, login or token.
 *
 * @internal
 */
final class StoredConnectionCheck
{
    public function __construct(
        public readonly string $channelCode,
        public readonly ApiEnvironment $environment,
        public readonly bool $successful,
        public readonly ?ConnectionTestStep $failedStep,
        public readonly ?ApiErrorCategory $errorCategory,
        public readonly ?ConfigurationProblem $configurationProblem,
        public readonly bool $simulated,
        public readonly string $correlationId,
        public readonly ?string $host,
        public readonly \DateTimeImmutable $checkedAt,
    ) {
    }

    /**
     * True when the test passed against the real API: a simulated (mock transport) success proves nothing
     * about the credentials, so a warning about an untested production profile must not accept it.
     */
    public function provesCredentials(): bool
    {
        return $this->successful && !$this->simulated;
    }
}
