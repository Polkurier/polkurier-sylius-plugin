<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\Result\OwnershipStatement;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountRef;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\DisplayText;

/**
 * Validates the raw answers of `get_system_info`, `get_bank_accounts` and `save_bank_account` (ADR-0021 W3), and
 * the whole account book for the status of the bank account list (W2, accountBook()).
 *
 * The API is untrusted and the SDK DTOs do not carry these fields, so the arrays that
 * BankAccountVerificationService returns are checked here, strictly: the feature flag counts only as a real `true`,
 * the statement is cleaned and never shortened, ids follow the Polkurier pattern, `verified` must be a real boolean.
 * A garbage row of the account book is skipped; a row of the local number that cannot be trusted, and a statement
 * that cannot be shown, are a malformed response. Pure: no I/O and no logging; the adapter logs.
 *
 * Used only by SdkBankAccountVerification, which hands the result to the port's callers.
 *
 * @internal
 */
final class BankAccountResponseReader
{
    /** Longest statement shown to the admin; a longer one is refused, never cut. */
    public const MAX_STATEMENT_LENGTH = 5000;

    /**
     * Most rows of the account book accepted; a merchant has a handful. A longer book is refused rather than
     * searched in part: a number missed past the limit would read as absent and be added again as a duplicate.
     */
    public const MAX_ROWS = 100;

    /** Pattern of a book entry id (e.g. "BA1"). */
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,32}\z/';

    private const MAX_VERSION = 1_000_000;

    /** Longest account name taken from the book. */
    private const MAX_NAME_LENGTH = 255;

    /**
     * Reads the feature flag and the statement of `get_system_info`.
     *
     * The flag must be a strict `true`; anything else (missing, "true", 1) means "unsupported". With the flag set the
     * statement must be usable, otherwise the admin could not be shown what they accept.
     *
     * @param array<array-key, mixed> $info          the `response` of `get_system_info`
     * @param string                  $correlationId id shared with the log record
     *
     * @throws TransportException MalformedResponse when the flag is set but the statement or its version is unusable
     */
    public function statement(array $info, string $correlationId): OwnershipStatement
    {
        $features = $info['features'] ?? null;
        if (!\is_array($features) || true !== ($features['bank_account_verification'] ?? null)) {
            return new OwnershipStatement(false);
        }

        $accounts = $info['bank_accounts'] ?? null;
        $text = \is_array($accounts) && \is_string($accounts['ownership_statement'] ?? null)
            ? DisplayText::multiLine($accounts['ownership_statement'], self::MAX_STATEMENT_LENGTH)
            : null;
        $version = \is_array($accounts) ? ($accounts['ownership_statement_version'] ?? null) : null;

        if (null === $text || !\is_int($version) || $version < 1 || $version > self::MAX_VERSION) {
            throw $this->malformed(ApiOperation::GetSystemInfo, $correlationId);
        }

        return new OwnershipStatement(true, $text, $version);
    }

    /**
     * Finds the book entry of the local number and its verification state in `get_bank_accounts`.
     *
     * Numbers are compared canonically (spaces, hyphens and the PL prefix do not matter). A book longer
     * than {@see self::MAX_ROWS} rows is refused, rows of the wrong shape are skipped, and the first match wins.
     * A matching row must be fully usable.
     *
     * @param array<array-key, mixed> $rows          the `response` of `get_bank_accounts`
     * @param string                  $localNumber   the local account number
     * @param string                  $correlationId id shared with the log record
     *
     * @throws TransportException MalformedResponse when the answer is not a list, has more than MAX_ROWS rows or the matching row lacks a
     *                            boolean `verified`, a valid id or a name
     */
    public function accountState(array $rows, #[\SensitiveParameter] string $localNumber, string $correlationId): RemoteAccountState
    {
        if (!array_is_list($rows) || \count($rows) > self::MAX_ROWS) {
            throw $this->malformed(ApiOperation::GetBankAccounts, $correlationId);
        }
        $canonical = WireFormat::polishBankAccount($localNumber);
        if (null === $canonical) {
            return new RemoteAccountState(null, false);
        }

        foreach ($rows as $row) {
            if (!\is_array($row) || !\is_string($row['number'] ?? null) || $canonical !== WireFormat::polishBankAccount($row['number'])) {
                continue;
            }

            return $this->trustedState($row) ?? throw $this->malformed(ApiOperation::GetBankAccounts, $correlationId);
        }

        return new RemoteAccountState(null, false);
    }

    /**
     * Reads the whole account book of `get_bank_accounts` for the bank account list (ADR-0021 W2).
     *
     * The list and size checks are those of accountState(). Rows without a string number that reads as a Polish
     * account number are skipped. For each canonical number the first row wins; when that row cannot be trusted
     * (the checks of accountState()), its number is kept with no state instead of failing the whole answer, so one bad
     * row hides the state of one account only.
     *
     * @param array<array-key, mixed> $rows          the `response` of `get_bank_accounts`
     * @param string                  $correlationId id shared with the log record
     *
     * @throws TransportException MalformedResponse when the answer is not a list or has more than MAX_ROWS rows
     */
    public function accountBook(array $rows, string $correlationId): ListedAccountBook
    {
        if (!array_is_list($rows) || \count($rows) > self::MAX_ROWS) {
            throw $this->malformed(ApiOperation::GetBankAccounts, $correlationId);
        }

        $states = [];
        foreach ($rows as $row) {
            if (!\is_array($row) || !\is_string($row['number'] ?? null)) {
                continue;
            }
            $canonical = WireFormat::polishBankAccount($row['number']);
            if (null === $canonical) {
                continue;
            }
            $key = ListedAccountBook::key($canonical);
            if (!\array_key_exists($key, $states)) {
                $states[$key] = $this->trustedState($row);
            }
        }

        return new ListedAccountBook($states);
    }

    /**
     * Whether the entry answered by `save_bank_account` is verified: only a strict `true` counts.
     *
     * @param array<array-key, mixed> $row the `response` of `save_bank_account`
     */
    public function isVerified(array $row): bool
    {
        return true === ($row['verified'] ?? null);
    }

    /**
     * The state of a book row whose number matched, or null when the row cannot be trusted: an id outside the
     * Polkurier pattern, an empty or too long name, or `verified` that is not a real boolean.
     *
     * @param array<array-key, mixed> $row a row with a string `number`
     */
    private function trustedState(array $row): ?RemoteAccountState
    {
        $number = $row['number'] ?? null;
        $id = $row['id'] ?? null;
        $name = $row['name'] ?? null;
        $verified = $row['verified'] ?? null;
        if (!\is_string($number) ||
            !\is_string($id) || 1 !== preg_match(self::ID_PATTERN, $id) ||
            !\is_string($name) || '' === trim($name) || mb_strlen($name) > self::MAX_NAME_LENGTH ||
            !\is_bool($verified)
        ) {
            return null;
        }

        return new RemoteAccountState(new RemoteAccountRef($id, $number, $name), $verified);
    }

    private function malformed(ApiOperation $operation, string $correlationId): TransportException
    {
        return new TransportException($operation, true, $correlationId, TransportFailureKind::MalformedResponse);
    }
}
