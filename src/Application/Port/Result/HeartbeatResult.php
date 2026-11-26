<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Outcome of a successful heartbeat.
 *
 * `simulated` is true when the mock transport answered; the admin UI must then make clear that
 * no real API was contacted.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class HeartbeatResult
{
    public function __construct(
        public readonly ?\DateTimeImmutable $serverTime,
        public readonly bool $simulated,
    ) {
    }
}
