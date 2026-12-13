<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;

/**
 * What the bank account list shows about the verification of one local payout account (ADR-0021 W2): the status, the
 * date of the local marker when there is one, and whether to offer the "Verify" button.
 *
 * of() is a pure function of three inputs, kept apart from Twig so the whole matrix is unit-tested:
 *  - the answer of the Polkurier account book (RemoteAccountBook::stateOf(); null when the book could not be read or
 *    its row could not be trusted),
 *  - the date of the local "verified" marker, given only when the marker belongs to the channel's current Polkurier
 *    account (BankAccount::isVerifiedFor()),
 *  - whether the transport is simulated (mock).
 *
 * The book wins where it knows the number. A number outside the book is never "not verified": Polkurier exposes no
 * state for it (ADR-0021 fact (g)), so it is Unknown unless the local marker says Verified. The stateless mock book
 * never learns of a verification, so on the mock transport the local marker also wins over a "not verified" entry.
 *
 * Used by BankAccountExtension (Twig) for the list cells; holds no account data.
 *
 * @internal
 */
final class AccountVerificationVerdict
{
    /**
     * @param AccountVerificationStatus $status     the status to show
     * @param \DateTimeImmutable|null   $verifiedAt date of the local marker shown with Verified; null when there is none
     */
    public function __construct(
        public readonly AccountVerificationStatus $status,
        public readonly ?\DateTimeImmutable $verifiedAt = null,
    ) {
    }

    /**
     * Judges the status of one list row.
     *
     * @param RemoteAccountState|null $remote          the book's answer for the number; null when the book is unavailable
     * @param bool                    $locallyVerified whether the local marker belongs to the channel's current account
     * @param \DateTimeImmutable|null $markedAt        date of that marker (ignored without $locallyVerified)
     * @param bool                    $simulated       whether the transport is the stateless mock
     */
    public static function of(?RemoteAccountState $remote, bool $locallyVerified, ?\DateTimeImmutable $markedAt, bool $simulated): self
    {
        $markedAt = $locallyVerified ? $markedAt : null;

        return match (true) {
            null !== $remote && $remote->isInBook() && $remote->verified => new self(AccountVerificationStatus::Verified, $markedAt),
            null !== $remote && $remote->isInBook() => $simulated && $locallyVerified
                ? new self(AccountVerificationStatus::Verified, $markedAt)
                : new self(AccountVerificationStatus::NotVerified),
            $locallyVerified => new self(AccountVerificationStatus::Verified, $markedAt),
            null !== $remote => new self(AccountVerificationStatus::Unknown),
            default => new self(AccountVerificationStatus::Unchecked),
        };
    }

    /** Whether the list offers the "Verify" button: for every status but Verified. */
    public function offersVerification(): bool
    {
        return AccountVerificationStatus::Verified !== $this->status;
    }
}
