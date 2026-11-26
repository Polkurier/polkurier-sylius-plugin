<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Snapshot of the rate-limit breaker of one API host, as ApiHostGuardInspector read it (R8 S6).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class HostGuardState
{
    /**
     * @param \DateTimeImmutable|null $blockedUntil        end of the current block; null when the host is not blocked now
     * @param int                     $consecutiveRefusals 429 answers in a row since the breaker last closed
     */
    public function __construct(
        public readonly ?\DateTimeImmutable $blockedUntil,
        public readonly int $consecutiveRefusals,
    ) {
    }
}
