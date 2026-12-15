<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * The two bank-account refusals of create_order (API 1.18.0, ADR-0021) that have a message of their own.
 *
 * Single source of the codes for BulkRunPolicy (benches cash on delivery in the channel) and for the single and bulk
 * create presenters (translation key). The values equal BankAccountSignalKind::NotVerified and ::Required.
 *
 * @internal
 */
enum BankAccountRefusal: string
{
    /** BANK_ACCOUNT_NOT_VERIFIED (35): the payout account is not verified; the refusal can name the masked accounts. */
    case NotVerified = 'BANK_ACCOUNT_NOT_VERIFIED';

    /** BANK_ACCOUNT_REQUIRED (36): no account in the address book for the COD balance. */
    case Required = 'BANK_ACCOUNT_REQUIRED';

    /**
     * Recognises a bank-account refusal by its API error code.
     *
     * @param string|null $code sanitized `error_code` of the attempt
     *
     * @return self|null null for any other or missing code
     */
    public static function ofCode(?string $code): ?self
    {
        return null === $code ? null : self::tryFrom($code);
    }

    /** Suffix of the `polkurier_sylius.shipment_create.*` flash key that words this refusal. */
    public function flashKeySuffix(): string
    {
        return match ($this) {
            self::NotVerified => 'rejected_bank_account_not_verified',
            self::Required => 'rejected_bank_account_required',
        };
    }
}
