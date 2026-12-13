<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

/**
 * Route names the payout account verification moves between for one kind of subject (ADR-0022 D2).
 *
 * The same five actions serve a shipment draft and a local bank account; only the routes differ. Handed to
 * VerificationNavigator, which generates every redirect and every form action from these fixed names and the subject
 * id, so no request parameter can choose a target.
 *
 * @internal
 */
final readonly class VerificationRoutes
{
    /**
     * @param string $statement     GET page with the account holder statement
     * @param string $code          GET page with the two-factor code form
     * @param string $send          POST action that sends the code
     * @param string $confirm       POST action that confirms the code
     * @param string $origin        page the admin returns to when the flow ends or is refused
     * @param bool   $originHasId   whether the origin route takes the subject id (a draft does, a list does not)
     */
    public function __construct(
        public string $statement,
        public string $code,
        public string $send,
        public string $confirm,
        public string $origin,
        public bool $originHasId,
    ) {
    }

    /** Routes of the verification started from a shipment draft; the admin returns to the draft. */
    public static function shipment(): self
    {
        return new self(
            'polkurier_sylius_admin_shipment_bank_verification_statement',
            'polkurier_sylius_admin_shipment_bank_verification_code',
            'polkurier_sylius_admin_shipment_bank_verification_send',
            'polkurier_sylius_admin_shipment_bank_verification_confirm',
            'polkurier_sylius_admin_shipment_draft_show',
            true,
        );
    }

    /** Routes of the verification started from a local bank account; the admin returns to the list of accounts. */
    public static function bankAccount(): self
    {
        return new self(
            'polkurier_sylius_admin_bank_account_verification_statement',
            'polkurier_sylius_admin_bank_account_verification_code',
            'polkurier_sylius_admin_bank_account_verification_send',
            'polkurier_sylius_admin_bank_account_verification_confirm',
            'polkurier_sylius_admin_bank_account_index',
            false,
        );
    }
}
