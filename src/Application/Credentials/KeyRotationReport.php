<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Credentials;

/**
 * What RotateEncryptionKey did, in counts only (R10 S7).
 *
 * Holds no token, ciphertext or key material, so the command can print every field. The failure is the class of the
 * exception that rolled the rewrite back, never its message.
 *
 * @internal
 */
final readonly class KeyRotationReport
{
    /**
     * @param KeyRotationOutcome $outcome            what happened
     * @param int                $tokenCount         stored tokens found (0 when the run stopped before reading them)
     * @param int                $unreadableCount    tokens the current key cannot decrypt
     * @param int                $rewrittenCount     tokens re-encrypted and committed (only for Rotated)
     * @param bool               $sharedWithPayments the current key file is also the Sylius payment encryption key
     * @param string|null        $failure            exception class that rolled back the rewrite (Failed only)
     */
    public function __construct(
        public KeyRotationOutcome $outcome,
        public int $tokenCount = 0,
        public int $unreadableCount = 0,
        public int $rewrittenCount = 0,
        public bool $sharedWithPayments = false,
        public ?string $failure = null,
    ) {
    }
}
