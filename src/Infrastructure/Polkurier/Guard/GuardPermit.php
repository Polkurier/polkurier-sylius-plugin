<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard;

/**
 * Admission ticket for one call to an API host; must be settled with the call's outcome.
 *
 * `probe` marks the single request allowed to test the host after a rate-limit block expired.
 *
 * @internal
 */
final class GuardPermit
{
    public function __construct(
        public readonly string $host,
        public readonly bool $probe,
    ) {
    }
}
