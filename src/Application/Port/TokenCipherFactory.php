<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;

/**
 * Creates a TokenCipher for a key file other than the configured one (R10 S7, ADR-0019 D8).
 *
 * Needed only by the encryption key rotation, which decrypts with the configured key and encrypts with a new key file
 * in the same run. The key format is the one of the configured cipher, so a key accepted here works once the plugin
 * configuration points to it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface TokenCipherFactory
{
    /**
     * Builds a cipher for the key file and proves it usable with an in-memory round trip.
     *
     * @param string $keyPath path of the key file; its content is never returned or printed
     *
     * @return TokenCipher cipher using that key only
     *
     * @throws TokenCipherException when the file is missing, unreadable or not a valid key
     */
    public function forKeyFile(string $keyPath): TokenCipher;
}
