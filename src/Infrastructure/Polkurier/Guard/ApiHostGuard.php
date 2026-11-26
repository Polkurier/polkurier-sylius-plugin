<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;

/**
 * Admission control for Polkurier API hosts: local request budget plus a rate-limit circuit breaker.
 *
 * Polkurier limits requests per client IP and every request sent during a block extends it
 * (docs/api-contracts.md, section 5), so all channels and profiles of an installation that talk to
 * the same host share one guard state. Every acquire() must be followed by exactly one settle().
 *
 * @internal
 */
interface ApiHostGuard
{
    /**
     * @throws RateLimitedException  refused locally: host blocked, probe in flight or budget exhausted
     * @throws ConfigurationException when the shared state cannot be read or written (fail closed)
     */
    public function acquire(string $host, ApiOperation $operation, string $correlationId): GuardPermit;

    /**
     * Records the outcome of an admitted call.
     *
     * @param int|null $retryAfterSeconds wait the server asked for with a 429 answer (Retry-After); only meaningful with
     *                                    GuardOutcome::RateLimited. The block lasts at least that long, bounded by the
     *                                    implementation; negative values are ignored
     *
     * @throws \Throwable when the shared state cannot be written; the caller logs it and keeps the call's own result
     */
    public function settle(GuardPermit $permit, GuardOutcome $outcome, ?int $retryAfterSeconds = null): void;
}
