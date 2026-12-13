<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;

/**
 * The payout account a verification is about, read from a shipment draft rebuilt from the order (ADR-0021 W3).
 *
 * Every verification action reads it again, never from the form or the session, so a draft whose account changed
 * meanwhile is verified for the account it would send now. Only a cash on delivery returned to a bank account (BA)
 * sends `codbankaccount`, so only that has an account to verify.
 *
 * @internal
 */
final class DraftPayoutAccount
{
    private function __construct()
    {
    }

    /**
     * @param ShipmentDraft $draft draft of the shipment, as ShipmentDraftProvider builds it
     *
     * @return PayoutAccount|null null without COD, with a return that needs no account, or without a labelled account
     */
    public static function of(ShipmentDraft $draft): ?PayoutAccount
    {
        $cod = $draft->request->getCashOnDelivery();
        $number = $cod?->getBankAccount();
        if (null === $cod || !$cod->getReturn()->requiresBankAccount() || null === $number || '' === $number ||
            null === $draft->bankAccountName || '' === trim($draft->bankAccountName)) {
            return null;
        }

        return new PayoutAccount($number, $draft->bankAccountName);
    }
}
