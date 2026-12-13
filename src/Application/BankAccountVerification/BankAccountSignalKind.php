<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * What the latest relevant attempt of a shipment says about its COD payout account (ADR-0021 W3).
 *
 * @internal
 */
enum BankAccountSignalKind: string
{
    /** create_order was refused with BANK_ACCOUNT_NOT_VERIFIED (35). */
    case NotVerified = 'BANK_ACCOUNT_NOT_VERIFIED';

    /** create_order was refused with BANK_ACCOUNT_REQUIRED (36): no account in the book for the COD balance. */
    case Required = 'BANK_ACCOUNT_REQUIRED';

    /** A verification of the payout account succeeded after the refusal. */
    case Verified = 'verified';
}
