<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Health;

/**
 * State of the rate-limit breaker of one API host, as the integration health report shows it (R9 S4).
 *
 * Immutable copy of what ApiHostGuardInspector read at one moment; `blocked` is decided against the report's clock.
 *
 * @internal
 */
final class HostGuardHealth
{
    /**
     * @param string                  $host                API host, as the guard keys it
     * @param bool                    $blocked             whether the breaker blocks calls to the host at the time of the report
     * @param \DateTimeImmutable|null $blockedUntil        end of the block; null when the host is not blocked
     * @param int                     $consecutiveRefusals 429 answers in a row since the breaker last closed
     */
    public function __construct(
        public readonly string $host,
        public readonly bool $blocked,
        public readonly ?\DateTimeImmutable $blockedUntil,
        public readonly int $consecutiveRefusals,
    ) {
    }
}
