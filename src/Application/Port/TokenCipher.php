<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;

/**
 * Encryption at rest of Polkurier API tokens.
 *
 * Tokens are stored only as cipher text produced here, with a key kept outside the database, so a
 * database dump or SQL log never reveals a usable credential. Only the persistence adapter that
 * builds an ApiProfile right before a call decrypts; the admin panel never does. Implementations
 * must fail closed: on any problem they throw instead of returning or storing plain text.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface TokenCipher
{
    /**
     * @param string $plainToken token entered by an administrator
     *
     * @return string cipher text safe to store in the database
     *
     * @throws TokenCipherException when the key is missing or invalid or encryption fails
     */
    public function encrypt(#[\SensitiveParameter] string $plainToken): string;

    /**
     * @param string $cipherText value previously returned by encrypt()
     *
     * @return string the plain token
     *
     * @throws TokenCipherException when the value is not cipher text of this key or the key is unusable
     */
    public function decrypt(string $cipherText): string;
}
