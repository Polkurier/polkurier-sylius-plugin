<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\Webservice\Enum\Http\ApiMethodEnum;
use Polkurier\Webservice\Service\AbstractService;

/**
 * Thin SDK service for the 1.18.0 calls whose answers the SDK 2.0.1 DTOs cannot carry (ADR-0021 W3).
 *
 * `get_system_info` (feature flag and statement), `get_bank_accounts` (rows with `verified`) and
 * `save_bank_account` with the statement flag are read or sent as raw arrays through the SDK's own request pipeline:
 * authorization, validation hook, HTTP status handling and error envelopes work as for any other SDK call. Returns
 * untrusted arrays that BankAccountResponseReader validates.
 *
 * Instances are created with `$webservice->service(self::class)`, which shares the facade's last-response holder
 * with the other services, so SdkCallExecutor sees the HTTP status of these calls too. Used only by
 * SdkBankAccountVerification.
 *
 * @internal
 */
final class BankAccountVerificationService extends AbstractService
{
    /**
     * `get_system_info`: server features and the account holder statement.
     *
     * @return array<array-key, mixed>
     */
    public function systemInfo(): array
    {
        return $this->requestRawArray(ApiMethodEnum::GetSystemInfo);
    }

    /**
     * `get_bank_accounts`: the account book.
     *
     * @return array<array-key, mixed>
     */
    public function bankAccounts(): array
    {
        return $this->requestRawArray(ApiMethodEnum::GetBankAccounts);
    }

    /**
     * `save_bank_account` with the accepted statement: verifies a book entry or adds a new one.
     *
     * @return array<array-key, mixed> the saved entry
     */
    public function saveBankAccount(OwnershipStatementSaveMessage $message): array
    {
        return $this->requestRawArray(ApiMethodEnum::SaveBankAccount, $message);
    }
}
