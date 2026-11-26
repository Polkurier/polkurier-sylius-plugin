<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Masked form of a COD payout bank account for lists, the draft page and dumps (ADR-0011 D7: stored
 * in plain text, masked wherever it is shown, never logged).
 *
 * Keeps only the last four digits, enough for the admin to tell accounts apart.
 *
 * @internal
 */
final class BankAccountMask
{
    private const VISIBLE_DIGITS = 4;

    /**
     * @param string $account account in any notation (NRB, IBAN, with spaces or hyphens)
     *
     * @return string `•••• 1234`, or `••••` when the value has fewer than five digits
     */
    public static function mask(string $account): string
    {
        $digits = (string) preg_replace('/\D+/', '', $account);
        if (strlen($digits) <= self::VISIBLE_DIGITS) {
            return '••••';
        }

        return '•••• ' . substr($digits, -self::VISIBLE_DIGITS);
    }
}
