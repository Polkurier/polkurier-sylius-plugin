<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\VerificationBudgetDecision;

/**
 * Installation-wide budget of bank account PIN attempts for one Polkurier account (ADR-0021 W3, SEC-20).
 *
 * Polkurier counts wrong PINs per account, for the API, its own panel and the COD balance together, whatever payout
 * number they were typed for: five in 15 minutes block bank account editing for 15 minutes, fifteen in a day for
 * 24 hours, and a correct PIN does not reset the count (`docs/api-contracts.md` 7a). The per-flow limit of
 * ConfirmBankAccountVerification lives in one admin session and one number; this budget is shared by every session
 * and every number of the account, so the plugin alone can never lock the merchant out. It counts every PIN sent,
 * not only wrong ones (the outcome is known only afterwards), and is consumed right before a `save_bank_account`
 * call that carries a non-empty PIN; not wired for the mock transport.
 *
 * ConfirmBankAccountVerification fails closed: on Unavailable (or an exception of an implementation) the PIN is not
 * sent.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface VerificationPinBudget
{
    /**
     * Takes one PIN attempt from the account's budget.
     *
     * @param string $accountKey SubmissionAccountKey of the Polkurier account (an opaque hash, never the login or a
     *                           payout number)
     *
     * @return VerificationBudgetDecision Granted when the PIN may be sent, Exhausted when the account used up its
     *                                    attempts for now, Unavailable when the budget could not be checked
     */
    public function tryConsume(string $accountKey): VerificationBudgetDecision;
}
