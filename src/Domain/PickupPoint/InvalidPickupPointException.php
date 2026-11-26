<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\PickupPoint;

/**
 * Raised when pickup point data (from the API adapter, the mock directory or the database) breaks a
 * pickup point invariant.
 *
 * The message names only the offending field, never its value: point data comes from an untrusted
 * API and must not reach logs verbatim.
 *
 * @internal
 */
final class InvalidPickupPointException extends \InvalidArgumentException
{
    public static function forField(string $field): self
    {
        return new self(sprintf('Invalid Polkurier pickup point: field "%s" is missing or malformed.', $field));
    }
}
