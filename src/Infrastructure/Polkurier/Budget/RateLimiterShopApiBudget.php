<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget;

use Polkurier\SyliusPlugin\Application\Port\ShopApiBudget;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * ShopApiBudget on Symfony sliding-window rate limiters shared by all application servers (same
 * cache pool and lock factory as the rate-limit guard).
 *
 * The optional per-account limiter (`checkout.account_budget`) is asked first, so an account at its
 * limit does not take units from the shop's budget; the shop's limiter (`checkout.shop_budget`, one
 * key for the whole installation) is asked next. When a limiter's storage fails the call is allowed:
 * the shared guard still protects the API limit, and a cache outage must not take pickup points out
 * of the checkout.
 *
 * @internal
 */
final class RateLimiterShopApiBudget implements ShopApiBudget
{
    /**
     * @param RateLimiterFactory      $limiter        the shop's budget
     * @param RateLimiterFactory|null $accountLimiter budget of one account; null when not configured
     */
    public function __construct(
        private readonly RateLimiterFactory $limiter,
        private readonly ?RateLimiterFactory $accountLimiter = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function tryConsume(string $accountScope): bool
    {
        if (null !== $this->accountLimiter && !$this->consume($this->accountLimiter, 'account_' . hash('sha256', $accountScope), 'account')) {
            return false;
        }

        return $this->consume($this->limiter, 'shop', 'shop');
    }

    private function consume(RateLimiterFactory $factory, string $key, string $budget): bool
    {
        try {
            return $factory->create($key)->consume()->isAccepted();
        } catch (\Throwable $error) {
            $this->logger->warning('Could not check the checkout API budget; the call is allowed.', ['budget' => $budget, 'limiter_exception' => $error::class]);

            return true;
        }
    }
}
