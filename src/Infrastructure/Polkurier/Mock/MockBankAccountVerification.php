<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\DefinitiveRefusalException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Query\VerificationSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\OwnershipStatement;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountBook;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountRef;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Payout account verification of the default `mock` transport: stateless, deterministic, no network traffic.
 *
 * The statement is always supported and clearly marked as a simulation; the two-factor code is `123456`, the PIN
 * is `1234`. To exercise the paths on a dev installation, put one of these markers (case-insensitive) in the
 * payout account's full local name (ADR-0021). The book entry the mock reports carries the name cut to 10 characters,
 * as the real book keeps it; a long name is never refused:
 *
 *  - `[mock:verified]` - the account is in the book as `BA1` and verified;
 *  - `[mock:in-book]`  - the account is in the book as `BA1`, not verified; without a marker it is not in the book;
 *    accountBook() answers the same for every account (MockAccountBook), so the bank account list shows these states;
 *  - `[mock:pin]`      - editing needs the PIN; a PIN other than `1234` is refused (FORBIDDEN);
 *  - `[mock:feature-off]` in the profile's login - the account reports the verification as not active (`get_system_info`);
 *  - `[mock:save-unknown]` - save_bank_account fails after "sending": TransportException, outcome unknown.
 *
 * verify() checks in the order of the API: PIN, missing code (TWO_FACTOR_CODE_REQUIRED), wrong code
 * (TWO_FACTOR_INVALID_CODE), then the unknown-outcome marker. Exceptions never carry the account number or the code.
 *
 * Application-layer port adapter; collaborates with the verification use case, MockTwoFactorChallenges shares
 * the markers' convention.
 *
 * @internal
 */
final class MockBankAccountVerification implements BankAccountVerification
{
    public const MARKER_VERIFIED = '[mock:verified]';

    public const MARKER_IN_BOOK = '[mock:in-book]';

    public const MARKER_PIN = '[mock:pin]';

    public const MARKER_SAVE_UNKNOWN = '[mock:save-unknown]';

    public const MARKER_FEATURE_OFF = '[mock:feature-off]';

    public const VALID_CODE = '123456';

    public const VALID_PIN = '1234';

    public const ENTRY_ID = 'BA1';

    public const STATEMENT_VERSION = 1;

    public const STATEMENT_TEXT = '[Symulacja] Oświadczam, że jestem posiadaczem albo współposiadaczem rachunku bankowego, na który mają być przekazywane pobrania, i że podane dane są prawdziwe.';

    public function statement(ApiProfile $profile, string $correlationId): OwnershipStatement
    {
        if (str_contains(strtolower($profile->getLogin()), self::MARKER_FEATURE_OFF)) {
            return new OwnershipStatement(false, null, null);
        }

        return new OwnershipStatement(true, self::STATEMENT_TEXT, self::STATEMENT_VERSION);
    }

    public function accountState(ApiProfile $profile, PayoutAccount $account, string $correlationId): RemoteAccountState
    {
        return self::bookState($account);
    }

    public function accountBook(ApiProfile $profile, string $correlationId): RemoteAccountBook
    {
        return new MockAccountBook();
    }

    /**
     * What the simulated account book says about a local account, from the markers in its name; shared by
     * accountState() and MockAccountBook so both answer alike.
     *
     * @param PayoutAccount $account the local account
     */
    public static function bookState(PayoutAccount $account): RemoteAccountState
    {
        $verified = self::has($account, self::MARKER_VERIFIED);
        if (!$verified && !self::has($account, self::MARKER_IN_BOOK)) {
            return new RemoteAccountState(null, false);
        }

        return new RemoteAccountState(new RemoteAccountRef(self::ENTRY_ID, $account->number, $account->bookName()), $verified);
    }

    public function pinRequired(ApiProfile $profile, PayoutAccount $account, string $correlationId): ?bool
    {
        return self::has($account, self::MARKER_PIN);
    }

    public function verify(ApiProfile $profile, VerificationSubmission $submission, string $correlationId): void
    {
        if (self::has($submission->account, self::MARKER_PIN) && self::VALID_PIN !== $submission->pin) {
            throw new DefinitiveRefusalException(ApiOperation::SaveBankAccount, true, $correlationId, 'FORBIDDEN');
        }
        if ('' === $submission->code) {
            throw new DefinitiveRefusalException(ApiOperation::SaveBankAccount, true, $correlationId, 'TWO_FACTOR_CODE_REQUIRED');
        }
        if (self::VALID_CODE !== $submission->code) {
            throw new DefinitiveRefusalException(ApiOperation::SaveBankAccount, true, $correlationId, 'TWO_FACTOR_INVALID_CODE');
        }
        if (self::has($submission->account, self::MARKER_SAVE_UNKNOWN)) {
            throw new TransportException(ApiOperation::SaveBankAccount, true, $correlationId, TransportFailureKind::Network);
        }
    }

    private static function has(PayoutAccount $account, string $marker): bool
    {
        return str_contains(strtolower($account->name), $marker);
    }
}
