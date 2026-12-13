<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Query\VerificationSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\OwnershipStatement;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountBook;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of the payout account verification calls of API 1.18.0 (ADR-0021 W3): `get_system_info`,
 * `get_bank_accounts`, `get_account_info` and `save_bank_account` with the account holder statement.
 *
 * The SDK 2.0.1 drops `verified` and `bank_accounts` and always sends `default=false`, so the http adapter talks to
 * these methods through its own thin service. Every call sends at most one request and never retries; a failed
 * `save_bank_account` is checked again with accountState(), never replayed.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface BankAccountVerification
{
    /**
     * The statement to show and whether the server supports the verification at all (`get_system_info`).
     *
     * @throws PolkurierApiException categorized and sanitized
     */
    public function statement(ApiProfile $profile, string $correlationId): OwnershipStatement;

    /**
     * The book entry with the account's canonical number and its verification state (`get_bank_accounts`).
     *
     * @throws PolkurierApiException categorized and sanitized; a book row without `verified` is a MalformedResponse
     */
    public function accountState(ApiProfile $profile, PayoutAccount $account, string $correlationId): RemoteAccountState;

    /**
     * The whole account book of the profile's account (`get_bank_accounts`), for the verification status of the bank
     * account list (ADR-0021 W2): exactly one request, never retried.
     *
     * Unlike accountState(), an untrustworthy row does not fail the answer: it only makes RemoteAccountBook::stateOf()
     * return null for its number, and rows of the wrong shape are skipped.
     *
     * @throws PolkurierApiException categorized and sanitized; an answer that is not a list or longer than the book
     *                               limit is a MalformedResponse
     */
    public function accountBook(ApiProfile $profile, string $correlationId): RemoteAccountBook;

    /**
     * Whether editing bank accounts needs the account PIN (`get_account_info`, `pin_locks`).
     *
     * @return bool|null null when the answer does not say; the FORBIDDEN refusal then asks for the PIN
     *
     * @throws PolkurierApiException categorized and sanitized
     */
    public function pinRequired(ApiProfile $profile, PayoutAccount $account, string $correlationId): ?bool;

    /**
     * Submits the accepted statement with the two-factor code (`save_bank_account`).
     *
     * Returns only when the API answered the account as verified.
     *
     * @throws PolkurierApiException a DefinitiveRefusalException for the refusals raised before saving (PIN, number,
     *                               statement, two-factor); otherwise categorized and sanitized, possibly
     *                               mayHaveBeenApplied(), and a success without `verified: true` is a MalformedResponse
     */
    public function verify(ApiProfile $profile, VerificationSubmission $submission, string $correlationId): void;
}
