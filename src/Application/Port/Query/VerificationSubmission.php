<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Query;

use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountRef;
use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;

/**
 * One `save_bank_account` call that submits the account holder statement (ADR-0021 W3).
 *
 * With a book entry the call carries its id, number and name unchanged; without one it adds the local account to
 * the book under its book name (the local label cut to 10 characters, PayoutAccount::bookName()). `ownership_statement_accepted` is always true here: the use case builds a
 * submission only after the admin ticked the statement. `default` is never sent (SDK 2.0.1 would send false and
 * clear the default payout account). Code, PIN and token are secrets of one request: masked in dumps, never logged.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class VerificationSubmission
{
    /**
     * @param PayoutAccount         $account     the local account (number and cut name for a new book entry; mock markers)
     * @param RemoteAccountRef|null $entry       the matching book entry, or null to add the account to the book
     * @param string                $challengeId two-factor token id
     * @param string                $code        two-factor code typed by the admin
     * @param string|null           $pin         bank account PIN when the account has one
     */
    public function __construct(
        public readonly PayoutAccount $account,
        public readonly ?RemoteAccountRef $entry,
        #[\SensitiveParameter]
        public readonly string $challengeId,
        #[\SensitiveParameter]
        public readonly string $code,
        #[\SensitiveParameter]
        public readonly ?string $pin = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'account' => BankAccountMask::mask($this->account->number),
            'entry' => $this->entry?->id,
            'challengeId' => '***',
            'code' => '***',
            'pin' => null === $this->pin ? null : '***',
        ];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A verification submission must not be serialized.');
    }
}
