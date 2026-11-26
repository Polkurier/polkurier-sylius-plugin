<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Api;

/**
 * Raised when an API profile is built from structurally invalid data.
 *
 * The message names only the offending field, never its value: URLs may carry userinfo and
 * the token is a secret.
 *
 * @internal
 */
final class InvalidApiProfileException extends \InvalidArgumentException
{
    public static function forField(string $field): self
    {
        return new self(sprintf('Invalid Polkurier API profile: field "%s" is missing or malformed.', $field));
    }
}
