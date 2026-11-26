<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * Raised when carrier data (from the API adapter or a cached snapshot) breaks a carrier invariant.
 *
 * The message names only the offending field, never its value: values come from an untrusted API
 * or from a cache entry and must not reach logs verbatim.
 *
 * @internal
 */
final class InvalidCarrierException extends \InvalidArgumentException
{
    public static function forField(string $field): self
    {
        return new self(sprintf('Invalid Polkurier carrier: field "%s" is missing or malformed.', $field));
    }
}
