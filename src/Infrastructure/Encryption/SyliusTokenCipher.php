<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Encryption;

use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Sylius\Component\Payment\Encryption\EncrypterInterface;

/**
 * TokenCipher backed by the Sylius encrypter (Halite, key read from a file; ADR-0007).
 *
 * The plugin owns its encrypter instance, built in strict mode, so it works even when Sylius
 * payment encryption is disabled and a value without the encryption marker is refused instead of
 * being returned as plain text. The Sylius class is experimental; this adapter is the only place
 * that depends on it. Underlying exceptions are dropped because their traces carry the input. Every failure
 * is caught, not only EncryptionException: a key file that is not a valid key makes Halite throw
 * RangeException or TypeError, and callers must still see the safe TokenCipherException.
 *
 * @internal
 */
final class SyliusTokenCipher implements TokenCipher
{
    /**
     * @param EncrypterInterface $encrypter Sylius encrypter created with strict decryption enabled
     */
    public function __construct(private readonly EncrypterInterface $encrypter)
    {
    }

    public function encrypt(#[\SensitiveParameter] string $plainToken): string
    {
        try {
            return $this->encrypter->encrypt($plainToken);
        } catch (\Throwable) {
            throw TokenCipherException::cannotEncrypt();
        }
    }

    public function decrypt(string $cipherText): string
    {
        if (!str_ends_with($cipherText, EncrypterInterface::ENCRYPTION_SUFFIX)) {
            throw TokenCipherException::cannotDecrypt();
        }

        try {
            return $this->encrypter->decrypt($cipherText);
        } catch (\Throwable) {
            throw TokenCipherException::cannotDecrypt();
        }
    }
}
