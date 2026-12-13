<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * Verification status of one local payout account as the bank account list shows it (ADR-0021 W2).
 *
 * Judged by AccountVerificationVerdict from the Polkurier account book, the local "verified" marker (ADR-0022
 * step 6) and the transport. The backed value is the stable token of the list's HTML attribute
 * `data-polkurier-bank-account-verification-status`.
 *
 * @internal
 */
enum AccountVerificationStatus: string
{
    /** Polkurier's book says verified, or the local marker of the current account says so where the book is silent. */
    case Verified = 'verified';

    /** The number is in Polkurier's book and Polkurier says it is not verified. */
    case NotVerified = 'not_verified';

    /** The book was read and the number is not in it: Polkurier exposes no state for such a number. */
    case Unknown = 'unknown';

    /** The book could not be read (or its row for this number could not be trusted) and there is no local marker. */
    case Unchecked = 'unchecked';
}
