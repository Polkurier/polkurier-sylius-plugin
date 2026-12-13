<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Query;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;

/**
 * The local COD payout account a verification is about (ADR-0021 W3): the account of the shipment draft.
 *
 * The number is the merchant's financial data: __debugInfo masks it and the object is not serialized. The name is
 * the full local label and stays as typed: the mock transports read their markers from it, as other mock adapters
 * read theirs from the request description. The Polkurier account book keeps only the first 10 characters of a name
 * and cuts the rest silently, so a number that is not in the book yet is added under bookName(), never under the
 * full label.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class PayoutAccount
{
    /**
     * @param string $number account as stored locally (26-digit NRB)
     * @param string $name   full local label of the account (may be longer than the book keeps, see bookName())
     */
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $number,
        public readonly string $name,
    ) {
    }

    /**
     * The name the Polkurier account book will hold for a new entry: the local name cut to the book's limit.
     *
     * Sent as the `name` of `save_bank_account` for an account that is not in the book yet, so the admin can be shown
     * the name that is really saved (`docs/api-contracts.md` 7a).
     */
    public function bookName(): string
    {
        return WireFormat::fitBankAccountName($this->name);
    }

    /**
     * Whether the book will cut the local name, so the admin should be told the saved name differs.
     */
    public function isBookNameShortened(): bool
    {
        return mb_strlen(trim($this->name), 'UTF-8') > WireLimits::BANK_ACCOUNT_BOOK_NAME_MAX_LENGTH;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['number' => BankAccountMask::mask($this->number), 'name' => $this->name];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A payout account must not be serialized.');
    }
}
