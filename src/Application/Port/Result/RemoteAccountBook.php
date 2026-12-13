<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;

/**
 * The Polkurier account book (`get_bank_accounts`) of one account, read once for the bank account list (ADR-0021 W2).
 *
 * Returned by BankAccountVerification::accountBook() and asked for each local payout account of a list page, so a
 * list of many accounts costs one API call per channel. Numbers are matched canonically, as accountState() matches
 * them, and the first matching row wins.
 *
 * stateOf() distinguishes three answers:
 *  - a RemoteAccountState with an entry: the number is in the book and `verified` is what Polkurier says;
 *  - a RemoteAccountState without an entry (isInBook() false): the number is not in the book (a local number that is
 *    not a Polish account number counts as absent, as in accountState()), so Polkurier exposes no state for it; it
 *    may still be accepted (ADR-0021 fact (g));
 *  - null: the first matching row of the book cannot be trusted (no valid id or name, no boolean `verified`), so
 *    nothing is known about this number. accountState() refuses the whole answer in that case; the list only
 *    treats this one row as if the book could not be read.
 *
 * Implementations hold full account numbers in memory only: they must not be serialized and must mask numbers in
 * dumps.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface RemoteAccountBook
{
    /**
     * What the book says about one local payout account.
     *
     * @param PayoutAccount $account the local account of a list row
     *
     * @return RemoteAccountState|null null when the book holds no trustworthy answer for this number (see the interface)
     */
    public function stateOf(PayoutAccount $account): ?RemoteAccountState;
}
