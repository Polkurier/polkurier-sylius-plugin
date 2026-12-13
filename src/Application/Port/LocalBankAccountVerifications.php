<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Writes the local, informational "payout account verified" marker of COD bank accounts (ADR-0022 step 6).
 *
 * Called by the verification use cases after Polkurier confirmed an account (or reported it already verified). The
 * marker only changes what the bank account list shows; it is never read back from the API and never decides whether
 * a shipment may be sent. Implementations must not let a storage failure escape: the outcome of the verification
 * stays as the API decided it, so a failed write is logged and swallowed.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface LocalBankAccountVerifications
{
    /**
     * Marks one local bank account as verified.
     *
     * @param int      $bankAccountId    id of the local BankAccount entity
     * @param string   $accountKey       SubmissionAccountKey of the Polkurier account the verification ran against
     * @param int|null $statementVersion statement version the verification was accepted under; null when unknown
     */
    public function markVerified(int $bankAccountId, string $accountKey, ?int $statementVersion): void;

    /**
     * Marks every bank account of the channel with this canonical number as verified (the subject was a shipment draft).
     *
     * @param string   $channelCode      channel whose accounts are considered; other channels are never touched
     * @param string   $canonicalNumber  account number in any notation; it is normalised before the comparison
     * @param string   $accountKey       SubmissionAccountKey of the Polkurier account the verification ran against
     * @param int|null $statementVersion statement version the verification was accepted under; null when unknown
     */
    public function markVerifiedByNumber(string $channelCode, string $canonicalNumber, string $accountKey, ?int $statementVersion): void;
}
