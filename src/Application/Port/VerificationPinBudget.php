<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Installation-wide budget of bank account PIN attempts for one payout account (ADR-0021 W3).
 *
 * Polkurier counts wrong PINs per account, for the API, its own panel and the COD balance together: five in
 * 15 minutes block bank account editing for 15 minutes, fifteen in a day for 24 hours, and a correct PIN does not
 * reset the count (`docs/api-contracts.md` 7a). The per-flow limit of ConfirmBankAccountVerification lives in one
 * admin session; this budget is shared by every session of the installation and keyed by the account fingerprint,
 * so the plugin alone can never lock the merchant out. Consumed only right before a `save_bank_account` call that
 * carries a non-empty PIN; not wired for the mock transport.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface VerificationPinBudget
{
    /**
     * Takes one PIN attempt from the account's budget.
     *
     * @param string $accountFingerprint opaque fingerprint of the Polkurier account and the canonical payout number;
     *                                   never the number itself
     *
     * @return bool false when the account used up its PIN attempts for now, so the PIN may not be sent
     */
    public function tryConsume(string $accountFingerprint): bool;
}
