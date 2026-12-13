<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * What Polkurier last said about the `features.bank_account_verification` flag of one account (ADR-0021 W3).
 *
 * Immutable value read from VerificationFeatureMemory; carries no account data.
 *
 * @internal
 */
final readonly class RememberedFeature
{
    /**
     * @param bool               $enabled   whether the flag was on when it was read
     * @param \DateTimeImmutable $checkedAt when the flag was read
     */
    public function __construct(
        public bool $enabled,
        public \DateTimeImmutable $checkedAt,
    ) {
    }
}
