<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Credentials;

use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\Result\StoredToken;
use Polkurier\SyliusPlugin\Application\Port\StoredTokenStore;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Application\Port\TokenCipherFactory;
use Psr\Log\LoggerInterface;

/**
 * Re-encrypts every stored Polkurier API token from the configured key to a new key file (R10 S7, ADR-0019 D8).
 *
 * Application use case behind `polkurier:encryption:rotate-key`. Checks first, writes last: the new key must be a
 * different file holding a different, usable key, and every stored token must decrypt with the current key; only then
 * are all tokens rewritten through StoredTokenStore in one transaction, each new ciphertext verified by decrypting it
 * with the new key. Any failure leaves every token as it was. It never rewrites the plugin configuration or a key
 * file: once it succeeds the operator points `polkurier_sylius.encryption.key_path` to the new file. By default the
 * plugin shares its key with Sylius payment encryption (ADR-0007); only plugin tokens are re-encrypted here, so the
 * old key file must stay in place for Sylius and the plugin moves to its own key.
 *
 * @internal
 */
final class RotateEncryptionKey
{
    private const PROBE = 'polkurier-rotation-probe';

    /**
     * @param TokenCipher             $currentCipher      cipher of the configured key
     * @param string                  $currentKeyPath     resolved `polkurier_sylius.encryption.key_path`
     * @param string|null             $paymentKeyPath     resolved Sylius payment encryption key path, null when not configured
     */
    public function __construct(
        private readonly TokenCipher $currentCipher,
        private readonly TokenCipherFactory $cipherFactory,
        private readonly StoredTokenStore $tokens,
        private readonly LoggerInterface $logger,
        private readonly string $currentKeyPath,
        private readonly ?string $paymentKeyPath,
    ) {
    }

    /**
     * Rotates (or, as a dry run, only verifies the rotation of) every stored token to the key in $newKeyPath.
     *
     * @param string $newKeyPath key file to re-encrypt with; must differ from the configured one
     * @param bool   $dryRun     true: check the new key and every token in memory, write nothing
     *
     * @return KeyRotationReport the outcome with counts only; never throws for an expected failure
     */
    public function __invoke(string $newKeyPath, bool $dryRun): KeyRotationReport
    {
        $shared = null !== $this->paymentKeyPath && self::samePath($this->currentKeyPath, $this->paymentKeyPath);

        if (self::samePath($this->currentKeyPath, $newKeyPath)) {
            return new KeyRotationReport(KeyRotationOutcome::SameKeyPath, sharedWithPayments: $shared);
        }

        try {
            $newCipher = $this->cipherFactory->forKeyFile($newKeyPath);
        } catch (TokenCipherException) {
            return new KeyRotationReport(KeyRotationOutcome::NewKeyUnusable, sharedWithPayments: $shared);
        }
        if ($this->decryptsWithCurrentKey($newCipher->encrypt(self::PROBE))) {
            return new KeyRotationReport(KeyRotationOutcome::SameKey, sharedWithPayments: $shared);
        }

        $stored = $this->tokens->all();
        $unreadable = 0;
        foreach ($stored as $token) {
            try {
                if ($dryRun) {
                    $this->reencrypt($token, $newCipher);
                } else {
                    $this->currentCipher->decrypt($token->cipherText);
                }
            } catch (TokenCipherException) {
                ++$unreadable;
            }
        }
        $count = \count($stored);
        if ($unreadable > 0) {
            return new KeyRotationReport(KeyRotationOutcome::UnreadableTokens, $count, $unreadable, sharedWithPayments: $shared);
        }
        if ($dryRun) {
            return new KeyRotationReport(KeyRotationOutcome::Verified, $count, sharedWithPayments: $shared);
        }

        try {
            $rewritten = $this->tokens->rewriteAll(fn (StoredToken $token): string => $this->reencrypt($token, $newCipher));
        } catch (\Throwable $exception) {
            $this->logger->error('Polkurier encryption key rotation failed and was rolled back; no stored token was changed.', [
                'exception_class' => $exception::class,
                'tokens' => $count,
            ]);

            return new KeyRotationReport(KeyRotationOutcome::Failed, $count, sharedWithPayments: $shared, failure: $exception::class);
        }

        $this->logger->notice('Polkurier API tokens re-encrypted with a new key; the configured key path must now point to the new key file.', [
            'tokens' => $rewritten,
        ]);

        return new KeyRotationReport(KeyRotationOutcome::Rotated, $count, rewrittenCount: $rewritten, sharedWithPayments: $shared);
    }

    /**
     * @throws TokenCipherException when the token cannot be decrypted with the current key or the new ciphertext does not decrypt back
     */
    private function reencrypt(StoredToken $token, TokenCipher $newCipher): string
    {
        $plain = $this->currentCipher->decrypt($token->cipherText);
        $cipherText = $newCipher->encrypt($plain);
        if ($newCipher->decrypt($cipherText) !== $plain) {
            throw TokenCipherException::cannotEncrypt();
        }

        return $cipherText;
    }

    private function decryptsWithCurrentKey(string $cipherText): bool
    {
        try {
            $this->currentCipher->decrypt($cipherText);

            return true;
        } catch (TokenCipherException) {
            return false;
        }
    }

    /** Same file: identical strings, or both resolve to the same real path (symlinks, "./", "../"). */
    private static function samePath(string $first, string $second): bool
    {
        if ($first === $second) {
            return true;
        }
        $firstReal = realpath($first);

        return false !== $firstReal && $firstReal === realpath($second);
    }
}
