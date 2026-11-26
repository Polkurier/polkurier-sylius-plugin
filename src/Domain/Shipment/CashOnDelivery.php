<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Cash on delivery of a shipment: the `COD` block of `create_order`.
 *
 * The amount is kept in minor units of $currency to avoid floats; the API takes PLN, so any other
 * currency is reported by the validator instead of being converted silently. The bank account is
 * personal or company financial data: masked in dumps, never serialized.
 *
 * @internal
 */
final class CashOnDelivery
{
    /**
     * @param int           $amountMinor amount to collect in minor units (grosze for PLN)
     * @param string        $currency    ISO 4217 currency code of the amount
     * @param CodSettlement $settlement  payout speed
     * @param CodReturn     $return      payout channel
     * @param string|null   $bankAccount IBAN or Polish account number for payout, null when none
     */
    public function __construct(
        private readonly int $amountMinor,
        private readonly string $currency,
        private readonly CodSettlement $settlement = CodSettlement::Standard,
        private readonly CodReturn $return = CodReturn::BankAccount,
        private readonly ?string $bankAccount = null,
    ) {
    }

    public function getAmountMinor(): int
    {
        return $this->amountMinor;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getSettlement(): CodSettlement
    {
        return $this->settlement;
    }

    public function getReturn(): CodReturn
    {
        return $this->return;
    }

    public function getBankAccount(): ?string
    {
        return $this->bankAccount;
    }

    /**
     * @return array<string, int|string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'amountMinor' => $this->amountMinor,
            'currency' => $this->currency,
            'settlement' => $this->settlement->value,
            'return' => $this->return->value,
            'bankAccount' => null === $this->bankAccount ? null : '***',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Cash on delivery data carries a bank account and must not be serialized.');
    }
}
