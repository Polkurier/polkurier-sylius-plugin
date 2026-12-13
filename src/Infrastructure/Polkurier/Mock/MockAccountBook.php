<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountBook;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountState;

/**
 * RemoteAccountBook of the default `mock` transport (ADR-0021 W2): answers from the markers in the local account's
 * name, exactly as MockBankAccountVerification::accountState() does (`[mock:verified]`, `[mock:in-book]`, no marker =
 * not in the book). Stateless: a verification done in the mock never changes what the book says.
 *
 * Holds no account data, so there is nothing to mask; it is still not serialized, like every book.
 *
 * @internal
 */
final class MockAccountBook implements RemoteAccountBook
{
    public function stateOf(PayoutAccount $account): RemoteAccountState
    {
        return MockBankAccountVerification::bookState($account);
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('An account book must not be serialized.');
    }
}
