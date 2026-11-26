<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Exception;

/**
 * Failure of TokenCipher. Carries a fixed message and never the token, the cipher text or the
 * underlying exception (whose trace could hold them), so it is safe to log and to show its kind.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class TokenCipherException extends \RuntimeException
{
    public static function cannotEncrypt(): self
    {
        return new self('Cannot encrypt the Polkurier API token: the encryption key is missing or invalid.');
    }

    public static function cannotDecrypt(): self
    {
        return new self('Cannot decrypt the stored Polkurier API token: the encryption key is missing or different, or the stored value is damaged.');
    }
}
