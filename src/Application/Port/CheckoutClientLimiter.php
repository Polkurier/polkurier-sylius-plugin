<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * Allowance of one checkout client (its network address) for calls that would reach Polkurier
 * (ADR-0009, decision 14; security audit M-1).
 *
 * Checked by the checkout use cases only after a cache miss, right before the shop's API budget, so
 * one client sending made-up pickup point ids cannot use up the budget shared by every customer.
 * Answers served from the cache never count. Implemented by the infrastructure on top of the current
 * HTTP request; the application never sees the address itself.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface CheckoutClientLimiter
{
    /**
     * Takes one call from the current client's allowance.
     *
     * @return bool false when the client reached its limit for now; true also when no client can be
     *              identified or the limiter is not available
     */
    public function tryConsume(): bool;
}
