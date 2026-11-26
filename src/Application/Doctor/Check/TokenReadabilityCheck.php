<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\StoredTokenStore;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;

/**
 * Checks that every stored API token can be decrypted with the configured key (R10 S7, ADR-0019 D8).
 *
 * Catches a replaced or wrong key file, a forgotten key path switch after `polkurier:encryption:rotate-key` and
 * damaged ciphertexts before an API call fails. Reads the tokens through StoredTokenStore and decrypts them in memory
 * with the TokenCipher; the plain values are dropped at once. Reports the channel code and environment of each
 * unreadable token, never a value; no token at all is ok.
 *
 * @internal
 */
final class TokenReadabilityCheck implements DiagnosticCheck
{
    public const ID = 'encryption.tokens';

    public function __construct(
        private readonly StoredTokenStore $tokens,
        private readonly TokenCipher $cipher,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $stored = $this->tokens->all();
        if ([] === $stored) {
            return [new CheckResult(self::ID, CheckStatus::Ok, 'No API token is stored yet.')];
        }

        $unreadable = [];
        foreach ($stored as $token) {
            try {
                $this->cipher->decrypt($token->cipherText);
            } catch (TokenCipherException) {
                $unreadable[] = sprintf('%s (%s)', $token->channelCode, $token->environment->value);
            }
        }

        if ([] !== $unreadable) {
            return [new CheckResult(self::ID, CheckStatus::Error, sprintf(
                '%d of %d stored API token(s) cannot be decrypted with the configured key: %s. Check the key path (after a key rotation it must point to the new key file) or enter these tokens again.',
                \count($unreadable),
                \count($stored),
                implode(', ', $unreadable),
            ))];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf('All %d stored API token(s) can be decrypted with the configured key.', \count($stored)))];
    }
}
