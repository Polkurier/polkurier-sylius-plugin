<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Credentials;

/**
 * Result kind of RotateEncryptionKey (R10 S7). Every outcome except Rotated leaves all stored tokens unchanged.
 *
 * @internal
 */
enum KeyRotationOutcome: string
{
    /** Every token was re-encrypted with the new key in one transaction. */
    case Rotated = 'rotated';

    /** Dry run: every token decrypts with the current key and re-encrypts with the new one; nothing was written. */
    case Verified = 'verified';

    /** The new key path is the configured one; re-encrypting would make the tokens unreadable for the other users of that file. */
    case SameKeyPath = 'same_key_path';

    /** The new key file holds the current key (e.g. a copy); rotating to it changes nothing. */
    case SameKey = 'same_key';

    /** The new key file is missing, unreadable or not a valid key. */
    case NewKeyUnusable = 'new_key_unusable';

    /** At least one token cannot be decrypted with the current key; it must be fixed before rotating. */
    case UnreadableTokens = 'unreadable_tokens';

    /** The rewrite failed and its transaction was rolled back. */
    case Failed = 'failed';

    /** True for the outcomes the command reports as success. */
    public function isSuccessful(): bool
    {
        return self::Rotated === $this || self::Verified === $this;
    }
}
