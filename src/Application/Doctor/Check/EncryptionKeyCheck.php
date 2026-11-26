<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Credentials\KeyFilePermissions;
use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;

/**
 * Checks that the token encryption key exists, is readable and works, without printing it.
 *
 * Verifies the key file on disk and round-trips a fixed dummy value through the TokenCipher (in memory, nothing is
 * stored). Only the key file path and its permission bits are reported, never its content. A key readable by group or
 * others is a warning: anyone who reads it can decrypt a database dump.
 *
 * @internal
 */
final class EncryptionKeyCheck implements DiagnosticCheck
{
    public const ID = 'encryption.key';

    private const PROBE = 'polkurier-diagnose-probe';

    /**
     * @param string $keyPath resolved `polkurier_sylius.encryption.key_path`
     */
    public function __construct(
        private readonly TokenCipher $cipher,
        private readonly string $keyPath,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $shown = $this->shownPath();

        if (!is_file($this->keyPath)) {
            return [new CheckResult(self::ID, CheckStatus::Error, sprintf('The encryption key file does not exist: %s. Tokens cannot be stored or read.', $shown))];
        }
        if (!is_readable($this->keyPath)) {
            return [new CheckResult(self::ID, CheckStatus::Error, sprintf('The encryption key file is not readable by this user: %s.', $shown))];
        }

        try {
            $roundTrip = $this->cipher->decrypt($this->cipher->encrypt(self::PROBE));
        } catch (TokenCipherException) {
            return [new CheckResult(self::ID, CheckStatus::Error, 'The encryption key is not usable: a test value could not be encrypted and decrypted. Check the key file.')];
        }
        if (self::PROBE !== $roundTrip) {
            return [new CheckResult(self::ID, CheckStatus::Error, 'The encryption key is not usable: a test value did not survive encryption.')];
        }

        $exposedMode = KeyFilePermissions::exposedMode($this->keyPath);
        if (null !== $exposedMode) {
            return [new CheckResult(self::ID, CheckStatus::Warning, sprintf('The encryption key works but its file is accessible to group or others (mode %04o): %s.', $exposedMode, $shown))];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf('The encryption key file is readable and encrypts and decrypts a test value: %s.', $shown))];
    }

    /**
     * The key path as shown in messages: canonical (no `..` segments, symlinks resolved) when the file exists, otherwise the configured string.
     */
    private function shownPath(): string
    {
        $real = realpath($this->keyPath);

        return false === $real ? $this->keyPath : $real;
    }
}
