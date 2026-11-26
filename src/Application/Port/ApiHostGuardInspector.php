<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Read-only view of the rate-limit breaker of an API host (R8 S6, ADR-0016 telemetry).
 *
 * Application port (R10 S12, ARCH-06): the health report and the status sync command depend on it; CacheApiHostGuard in
 * the infrastructure layer implements it.
 *
 * Lets diagnostics (the status sync command) say how long a host stays blocked after a 429 without taking the guard's
 * lock, consuming the request budget or writing the shared state, so looking never changes what the guard does.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ApiHostGuardInspector
{
    /**
     * Reads the breaker state of one host as it is stored now.
     *
     * @param string $host API host, as the guard keys it
     *
     * @return HostGuardState closed (no block, no refusals) when nothing is stored or the store cannot be read
     */
    public function inspect(string $host): HostGuardState;
}
