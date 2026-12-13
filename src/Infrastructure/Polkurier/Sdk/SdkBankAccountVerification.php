<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Query\VerificationSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\OwnershipStatement;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountBook;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * BankAccountVerification of the `http` transport: the 1.18.0 payout account calls over the SDK (ADR-0021 W3).
 *
 * Sits in the infrastructure layer behind the BankAccountVerification port and is used by the verification use
 * cases of the admin. Every call goes through SdkCallExecutor exactly once (host allowlist, shared guard, sanitized
 * error taxonomy) and is never retried. `get_system_info`, `get_bank_accounts` and `save_bank_account` use
 * BankAccountVerificationService because the SDK DTOs drop `verified` and `bank_accounts` and always send
 * `default=false`; their raw answers are validated by BankAccountResponseReader. `pinRequired` uses the typed SDK
 * `get_account_info`.
 * accountBook() reads the same `get_bank_accounts` as accountState() but keeps the whole book for the bank account list
 * (ADR-0021 W2).
 *
 * A new account is sent under PayoutAccount::bookName() (the
 * book cuts a longer name silently); an existing entry is repeated under its own name, uncut. The `name` of the save
 * response is never read: BankAccountResponseReader::isVerified looks at `verified` only, because the answer may echo
 * the full name while the book holds the cut one.
 *
 * The answers are untrusted. A success of `save_bank_account` without `verified: true` is a malformed response with
 * requestSent true, so the caller treats the outcome as unknown and checks the book again. Logs carry the correlation
 * id, operation, host and environment only: never the two-factor code, token id, PIN, an account number or an API text.
 *
 * @internal
 */
final class SdkBankAccountVerification implements BankAccountVerification
{
    /**
     * @param SdkCallExecutor               $executor the shared executor of the plugin's SDK calls
     * @param LoggerInterface               $logger   the `polkurier` channel
     * @param BankAccountResponseReader     $reader   validator of the raw answers
     */
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly BankAccountResponseReader $reader = new BankAccountResponseReader(),
    ) {
    }

    public function statement(ApiProfile $profile, string $correlationId): OwnershipStatement
    {
        $info = $this->executor->execute(
            $profile,
            ApiOperation::GetSystemInfo,
            static fn (PolkurierWebservice $webservice): array => $webservice->service(BankAccountVerificationService::class)->systemInfo(),
            $correlationId,
        );

        try {
            return $this->reader->statement($info, $correlationId);
        } catch (TransportException $malformed) {
            $this->logMalformed($profile, ApiOperation::GetSystemInfo, $correlationId);

            throw $malformed;
        }
    }

    public function accountState(ApiProfile $profile, PayoutAccount $account, string $correlationId): RemoteAccountState
    {
        $rows = $this->executor->execute(
            $profile,
            ApiOperation::GetBankAccounts,
            static fn (PolkurierWebservice $webservice): array => $webservice->service(BankAccountVerificationService::class)->bankAccounts(),
            $correlationId,
        );

        try {
            return $this->reader->accountState($rows, $account->number, $correlationId);
        } catch (TransportException $malformed) {
            $this->logMalformed($profile, ApiOperation::GetBankAccounts, $correlationId);

            throw $malformed;
        }
    }

    public function accountBook(ApiProfile $profile, string $correlationId): RemoteAccountBook
    {
        $rows = $this->executor->execute(
            $profile,
            ApiOperation::GetBankAccounts,
            static fn (PolkurierWebservice $webservice): array => $webservice->service(BankAccountVerificationService::class)->bankAccounts(),
            $correlationId,
        );

        try {
            return $this->reader->accountBook($rows, $correlationId);
        } catch (TransportException $malformed) {
            $this->logMalformed($profile, ApiOperation::GetBankAccounts, $correlationId);

            throw $malformed;
        }
    }

    public function pinRequired(ApiProfile $profile, PayoutAccount $account, string $correlationId): ?bool
    {
        return $this->executor->execute(
            $profile,
            ApiOperation::GetAccountInfo,
            static fn (PolkurierWebservice $webservice): ?bool => $webservice->account()->getAccountInfo()->pinLocks?->bankAccountsEdit,
            $correlationId,
        );
    }

    public function verify(ApiProfile $profile, VerificationSubmission $submission, string $correlationId): void
    {
        $entry = $submission->entry;
        $message = new OwnershipStatementSaveMessage(
            $entry?->id,
            $entry->number ?? $submission->account->number,
            $entry->name ?? $submission->account->bookName(),
            $submission->challengeId,
            $submission->code,
            $submission->pin,
        );

        $saved = $this->executor->execute(
            $profile,
            ApiOperation::SaveBankAccount,
            static fn (PolkurierWebservice $webservice): array => $webservice->service(BankAccountVerificationService::class)->saveBankAccount($message),
            $correlationId,
        );

        if (!$this->reader->isVerified($saved)) {
            $this->logMalformed($profile, ApiOperation::SaveBankAccount, $correlationId);

            throw new TransportException(ApiOperation::SaveBankAccount, true, $correlationId, TransportFailureKind::MalformedResponse);
        }
    }

    private function logMalformed(ApiProfile $profile, ApiOperation $operation, string $correlationId): void
    {
        $this->logger->warning('Polkurier ' . $operation->value . ' response is not usable.', [
            'correlation_id' => $correlationId,
            'operation' => $operation->value,
            'host' => $profile->getHost(),
            'environment' => $profile->getEnvironment()->value,
        ]);
    }
}
