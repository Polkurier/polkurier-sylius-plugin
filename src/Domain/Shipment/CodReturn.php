<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Channel through which the collected cash on delivery is returned, sent as `COD.return_cod`.
 *
 * Only a bank account return needs `codbankaccount` (`docs/api-contracts.md` 6.5).
 *
 * @internal
 */
enum CodReturn: string
{
    /** Return method a draft inherits until the admin chooses another one (ADR-0011 D6, ADR-0014 W4-D2). */
    public const DEFAULT = self::BankAccount;

    case BankAccount = 'BA';
    case PostOffice = 'PO';
    case MoneyBox = 'MB';

    public function requiresBankAccount(): bool
    {
        return self::BankAccount === $this;
    }
}
