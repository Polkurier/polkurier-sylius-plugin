<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

/**
 * What a payout account verification is run for (ADR-0021 W3): the shipment whose create_order was refused, or a
 * local bank account entered without any shipment.
 *
 * @internal
 */
enum VerificationSubjectKind: string
{
    /** The verification follows a BANK_ACCOUNT_NOT_VERIFIED refusal of a shipment's create_order. */
    case Shipment = 'shipment';

    /** The verification is started for a local bank account, independently of any shipment. */
    case BankAccount = 'bank_account';
}
