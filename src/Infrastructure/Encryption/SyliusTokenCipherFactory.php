<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Encryption;

use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Application\Port\TokenCipherFactory;
use Sylius\Component\Payment\Encryption\Encrypter;

/**
 * TokenCipherFactory building the same cipher as the configured one: SyliusTokenCipher over a strict Sylius Encrypter.
 *
 * Infrastructure adapter of the key rotation (R10 S7). The Sylius encrypter loads its key lazily, so the factory
 * round-trips a fixed dummy value right away; a missing, unreadable or malformed key file fails here, before any
 * stored token is touched.
 *
 * @internal
 */
final class SyliusTokenCipherFactory implements TokenCipherFactory
{
    private const PROBE = 'polkurier-key-probe';

    public function forKeyFile(string $keyPath): TokenCipher
    {
        if (!is_file($keyPath) || !is_readable($keyPath)) {
            throw TokenCipherException::cannotEncrypt();
        }

        $cipher = new SyliusTokenCipher(new Encrypter($keyPath, true));

        try {
            $roundTrip = $cipher->decrypt($cipher->encrypt(self::PROBE));
        } catch (\Throwable) {
            // Halite lets a malformed (non-hex) key file escape as \RangeException; any failure means "unusable key",
            // and the original exception is dropped because its trace may carry the file content.
            throw TokenCipherException::cannotEncrypt();
        }
        if (self::PROBE !== $roundTrip) {
            throw TokenCipherException::cannotEncrypt();
        }

        return $cipher;
    }
}
