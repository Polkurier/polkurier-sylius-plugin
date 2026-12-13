<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountBook;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;
use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;

/**
 * RemoteAccountBook of the `http` transport: the rows of one `get_bank_accounts` answer, validated by
 * BankAccountResponseReader::accountBook() (ADR-0021 W2).
 *
 * Rows are indexed by a SHA-256 of the canonical number, so the index itself holds no account number; the full
 * numbers live only in the RemoteAccountRef entries, which mask themselves in dumps. A number whose first matching
 * row could not be trusted is kept with a null state. The object is never serialized and __debugInfo shows masks only.
 *
 * Built only by BankAccountResponseReader; read by the bank account list through the port.
 *
 * @internal
 */
final class ListedAccountBook implements RemoteAccountBook
{
    /**
     * @param array<string, RemoteAccountState|null> $states state per SHA-256 of the canonical number (see key()); null
     *                                                        for a number whose first matching row is untrustworthy
     */
    public function __construct(private readonly array $states)
    {
    }

    /**
     * The index key of a canonical account number.
     *
     * @param string $canonical number as returned by WireFormat::polishBankAccount()
     */
    public static function key(#[\SensitiveParameter] string $canonical): string
    {
        return hash('sha256', $canonical);
    }

    public function stateOf(PayoutAccount $account): ?RemoteAccountState
    {
        $canonical = WireFormat::polishBankAccount($account->number);
        if (null === $canonical) {
            return new RemoteAccountState(null, false);
        }

        $key = self::key($canonical);

        return \array_key_exists($key, $this->states) ? $this->states[$key] : new RemoteAccountState(null, false);
    }

    /**
     * @return array{entries: list<array{id: string, number: string, verified: bool}>, untrusted: int}
     */
    public function __debugInfo(): array
    {
        $entries = [];
        $untrusted = 0;
        foreach ($this->states as $state) {
            if (null === $state?->entry) {
                ++$untrusted;

                continue;
            }
            $entries[] = ['id' => $state->entry->id, 'number' => BankAccountMask::mask($state->entry->number), 'verified' => $state->verified];
        }

        return ['entries' => $entries, 'untrusted' => $untrusted];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('An account book must not be serialized.');
    }
}
