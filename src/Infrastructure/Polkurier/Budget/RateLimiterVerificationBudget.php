<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget;

use Polkurier\SyliusPlugin\Application\Port\Result\VerificationBudgetDecision;
use Polkurier\SyliusPlugin\Application\Port\VerificationCodeBudget;
use Polkurier\SyliusPlugin\Application\Port\VerificationPinBudget;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * VerificationCodeBudget and VerificationPinBudget on Symfony sliding-window rate limiters shared by all application
 * servers (the same storage and lock factory as the checkout budgets, ADR-0021 W3).
 *
 * One instance serves one budget (codes or PINs) and may stack several windows; every window must accept, the
 * shortest is asked first so a refused attempt does not take from the longer ones. The key is the Polkurier account
 * (SubmissionAccountKey), because the service counts PINs and live tokens per account, not per payout number
 * (SEC-20); the limiter key is a hash of it. A refused window answers Exhausted. The first failing window answers
 * Unavailable without asking the others, and what that means is decided by the use case: the code budget fails open,
 * the PIN budget fails closed. Logs carry the budget name, the window index and the exception class only.
 *
 * @internal
 */
final class RateLimiterVerificationBudget implements VerificationCodeBudget, VerificationPinBudget
{
    /** Codes (register or resend) one Polkurier account may be sent from the whole installation: [limit, interval]. */
    public const CODE_WINDOWS = [[8, '15 minutes']];

    /**
     * PIN attempts one Polkurier account may make from the whole installation: [limit, interval] per window, shortest
     * first. They must stay below the service's own blocks (5 wrong in 15 minutes, 15 a day) in the worst case, and
     * Symfony's sliding window only approximates a true sliding count: right after a window turns over it weighs the
     * previous one linearly, so up to L + |{j < L : j * I / L < S}| hits can land in a span S. A 15-minute window of 3
     * would allow 6 in 15 minutes and a daily window of 10 would allow 20 a day; 3 per 45 minutes and 7 a day keep the
     * worst case at 4 and 14.
     */
    public const PIN_WINDOWS = [[3, '45 minutes'], [7, '24 hours']];

    /**
     * @param string                   $budget   name of the budget in limiter keys and logs (`code`, `pin`)
     * @param list<RateLimiterFactory> $limiters windows that must all accept, shortest first
     */
    public function __construct(
        private readonly string $budget,
        private readonly array $limiters,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function tryConsume(string $accountKey): VerificationBudgetDecision
    {
        $key = $this->budget . '_' . hash('sha256', $accountKey);
        foreach ($this->limiters as $window => $limiter) {
            try {
                if (!$limiter->create($key)->consume()->isAccepted()) {
                    return VerificationBudgetDecision::Exhausted;
                }
            } catch (\Throwable $error) {
                $this->logger->warning('Could not check the bank account verification budget.', [
                    'budget' => $this->budget,
                    'window' => $window,
                    'limiter_exception' => $error::class,
                ]);

                return VerificationBudgetDecision::Unavailable;
            }
        }

        return VerificationBudgetDecision::Granted;
    }
}
