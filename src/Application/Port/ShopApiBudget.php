<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Share of the installation's API budget that calls made from the shop checkout may use (ADR-0009,
 * decision 14).
 *
 * The shared rate-limit guard protects the Polkurier limit as a whole; this budget keeps customers
 * browsing pickup points from starving admin operations such as `create_order`. An installation may
 * also cap the share of one Polkurier account, so traffic of one channel cannot use up the budget of
 * the others. Consumed only right before a real API call, never for answers served from the cache.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShopApiBudget
{
    /**
     * Takes one call from the budget of the account and then from the shop's budget.
     *
     * @param string $accountScope opaque, stable identifier of the Polkurier account the call is made
     *                             for (see AccountCacheKey::scope()); never a plain login
     *
     * @return bool false when the account's or the shop's share is used up for now
     */
    public function tryConsume(string $accountScope): bool;
}
