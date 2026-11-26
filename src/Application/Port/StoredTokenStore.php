<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\StoredToken;

/**
 * Bulk access to the stored API token ciphertexts of every channel and environment (R10 S7, ADR-0019 D8).
 *
 * Port of the encryption key rotation and the token readability check of polkurier:diagnose. Only ciphertexts move
 * through it; decrypting and encrypting belongs to the caller (TokenCipher). The rewrite is all-or-nothing: the
 * implementation runs it in one database transaction with the rows locked, so a failure on any row leaves every
 * stored token as it was.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface StoredTokenStore
{
    /**
     * Reads every stored token without locking, e.g. for a dry run or a diagnostic check.
     *
     * @return list<StoredToken> ordered by channel code, sandbox before production; profiles without a token are skipped
     */
    public function all(): array;

    /**
     * Replaces every stored token ciphertext by the value the callback returns, in one transaction.
     *
     * The rows are locked for the whole rewrite, so a concurrent edit waits instead of being lost or mixed with the new
     * key. Any exception (from the callback or the database) rolls the transaction back and is rethrown unchanged.
     *
     * @param \Closure(StoredToken): string $reencrypt returns the new ciphertext of one token
     *
     * @return int number of rewritten tokens
     *
     * @throws \Throwable whatever the callback or the database threw; nothing has been changed then
     */
    public function rewriteAll(\Closure $reencrypt): int;
}
