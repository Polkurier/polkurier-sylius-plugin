<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;

/**
 * COD payout bank account of a channel as returned by ShippingConfiguration (D6, D7).
 *
 * The number is the merchant's financial data: never logged; __debugInfo masks it and the object is
 * not serialized.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ConfiguredBankAccount
{
    /**
     * @param int    $id     id of the polkurier_bank_account row
     * @param string $name   admin label; sent as the name of a new Polkurier account book entry when the account is verified (ADR-0021 W3)
     * @param string $number account as stored (26-digit NRB after normalisation)
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $number,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'number' => BankAccountMask::mask($this->number)];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new \LogicException('A bank account must not be serialized.');
    }
}
