<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\Webservice\Api\MessageInterface;
use Polkurier\Webservice\Entity\BankAccount;
use Polkurier\Webservice\Log\Attribute\PersonalData;
use Polkurier\Webservice\Log\Attribute\Sensitive;
use Polkurier\Webservice\Serializer\Attribute\OmitWhenEmpty;
use Symfony\Component\Serializer\Attribute\SerializedName;

/**
 * Request body of `save_bank_account` that carries the accepted account holder statement (API 1.18.0, ADR-0021 W3).
 *
 * The SDK 2.0.1 message cannot be used: it has no `ownership_statement_accepted` and its bank account entity always
 * sends `default=false`, which clears the default payout account of an account that already has the flag. This
 * message sends exactly the fields the call needs and never `default`. The class implements only the SDK's marker
 * interface, so the SDK serializer sends every public property under its wire name: there must be no other public
 * property or getter here, or it would go on the wire too.
 *
 * `id` is present only when updating a book entry (number and name then repeat the entry unchanged); a new account
 * has none and carries the name already cut to the book's limit (PayoutAccount::bookName()), because the
 * service would cut it silently; an update repeats the book's own name uncut. `ownership_statement_accepted` is always true: the use case builds a message only after the admin ticked
 * the statement. Token, code and PIN are secrets of one request and are marked for the SDK log redaction.
 *
 * Built by SdkBankAccountVerification and sent by BankAccountVerificationService.
 *
 * @internal
 */
final readonly class OwnershipStatementSaveMessage implements MessageInterface
{
    /** Wire name of the flag; the SDK has no constant for it (API 1.18.0). */
    public const FIELD_OWNERSHIP_STATEMENT_ACCEPTED = 'ownership_statement_accepted';

    /**
     * @param string|null $id                          book entry id, or null for a new account
     * @param string      $number                      account number (as stored in the book for an update)
     * @param string      $name                        account name (cut to 10 characters for a new account; as stored in the book for an update)
     * @param string      $twoFactorToken              id of the registered token
     * @param string      $twoFactorCode               code typed by the admin
     * @param string|null $accessPin                   bank account PIN, when the account has one
     */
    public function __construct(
        #[SerializedName(BankAccount::FIELD_ID)]
        #[OmitWhenEmpty]
        public ?string $id,
        #[SerializedName(BankAccount::FIELD_NUMBER)]
        #[PersonalData]
        public string $number,
        #[SerializedName(BankAccount::FIELD_NAME)]
        public string $name,
        #[SerializedName('two_factor_token')]
        #[Sensitive]
        public string $twoFactorToken,
        #[SerializedName('two_factor_code')]
        #[Sensitive]
        public string $twoFactorCode,
        #[SerializedName('access_pin')]
        #[OmitWhenEmpty]
        #[Sensitive]
        public ?string $accessPin = null,
    ) {
    }

    /**
     * The statement flag: a constant true, so no caller can send the message without the acceptance.
     */
    #[SerializedName(self::FIELD_OWNERSHIP_STATEMENT_ACCEPTED)]
    public function getOwnershipStatementAccepted(): bool
    {
        return true;
    }
}
