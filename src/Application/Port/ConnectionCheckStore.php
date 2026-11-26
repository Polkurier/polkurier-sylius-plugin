<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Connection\ConnectionTestReport;
use Polkurier\SyliusPlugin\Application\Connection\StoredConnectionCheck;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Persistence of the last connection test result per channel settings and environment (ADR-0018 D4, D6).
 *
 * One entry per (channel, environment); a new save replaces the previous one. The entry is bound to the API profile
 * (URL, login, token) saved at the time of the test, so any change of that profile makes last() return null: a
 * result never outlives the credentials it was obtained with. Written by TestConnection, read by the admin UI.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ConnectionCheckStore
{
    /**
     * Stores (replaces) the result of a test for the report's channel and environment.
     *
     * Does nothing when the channel has no saved settings.
     *
     * @param ConnectionTestReport $report    the sanitized outcome of the test
     * @param string|null          $host      API host the test contacted; null when no profile was loaded
     * @param \DateTimeImmutable   $checkedAt when the test finished
     *
     * @throws \Throwable when the database refuses the write; the caller keeps the test result
     */
    public function save(ConnectionTestReport $report, ?string $host, \DateTimeImmutable $checkedAt): void;

    /**
     * The last result for the profile that is saved now.
     *
     * @return StoredConnectionCheck|null null when never tested, or when the profile changed since the test
     */
    public function last(string $channelCode, ApiEnvironment $environment): ?StoredConnectionCheck;
}
