<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget;

use Polkurier\SyliusPlugin\Application\Port\VerificationCodeBudget;
use Polkurier\SyliusPlugin\Application\Port\VerificationPinBudget;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * VerificationCodeBudget and VerificationPinBudget on Symfony sliding-window rate limiters shared by all application
 * servers (the same storage and lock factory as the checkout budgets, ADR-0021 W3).
 *
 * One instance serves one budget (codes or PINs) and may stack several windows (PINs: 15 minutes and a day); every
 * window must accept, the shortest is asked first so a refused attempt does not take from the longer ones. The
 * limiter key is a hash of the account fingerprint, so neither the number nor the login reaches the cache. When a
 * limiter's storage fails the attempt is allowed with a warning, like RateLimiterShopApiBudget: the per-flow limits
 * still apply, and a cache outage must not take the verification away. Logs carry the budget name and the exception
 * class only.
 *
 * @internal
 */
final class RateLimiterVerificationBudget implements VerificationCodeBudget, VerificationPinBudget
{
    /** Codes (register or resend) one account may be sent from the whole installation: [limit, interval]. */
    public const CODE_WINDOWS = [[8, '15 minutes']];

    /**
     * PIN attempts one account may make from the whole installation, below the service's own blocks (5 wrong in
     * 15 minutes, 15 a day): [limit, interval] per window, shortest first.
     */
    public const PIN_WINDOWS = [[3, '15 minutes'], [10, '24 hours']];

    /**
     * @param string                   $budget   name of the budget in limiter keys and logs (`codes`, `pins`)
     * @param list<RateLimiterFactory> $limiters windows that must all accept, shortest first
     */
    public function __construct(
        private readonly string $budget,
        private readonly array $limiters,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function tryConsume(string $accountFingerprint): bool
    {
        $key = $this->budget . '_' . hash('sha256', $accountFingerprint);
        foreach ($this->limiters as $window => $limiter) {
            try {
                if (!$limiter->create($key)->consume()->isAccepted()) {
                    return false;
                }
            } catch (\Throwable $error) {
                $this->logger->warning('Could not check the bank account verification budget; the attempt is allowed.', [
                    'budget' => $this->budget,
                    'window' => $window,
                    'limiter_exception' => $error::class,
                ]);
            }
        }

        return true;
    }
}
