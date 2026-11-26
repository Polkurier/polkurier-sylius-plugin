<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Outcome of a successful credentials check (a rejection is reported as an exception).
 *
 * `simulated` is true when the mock transport answered without contacting the API.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class CredentialsVerificationResult
{
    public function __construct(
        public readonly bool $simulated,
    ) {
    }
}
