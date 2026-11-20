<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Random\Randomizer;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * ApiHostGuard keeping per-host state in a PSR-6 pool, mutated under a Symfony lock.
 *
 * Breaker rules (constants from the API contract, not configuration):
 * - after a rate-limit refusal the host is blocked for 60 s, doubled for every consecutive refusal
 *   up to 900 s, plus a positive jitter so several installations behind one IP do not return in
 *   lock-step;
 * - when the block expires exactly one probe request is let through; its answer closes the breaker,
 *   another refusal reopens it with a longer block;
 * - answers to ordinary requests do not close an open breaker (they may predate the block).
 *
 * The local budget (sliding window, default 250 per 60 s) uses Symfony RateLimiter on the same pool
 * and is consumed inside the lock. Exhausting it refuses locally without opening the breaker.
 * Pool, lock factory, clock and randomizer are injected; any store failure refuses the call
 * (fail closed), because a request sent during a block would extend it.
 */
final class CacheApiHostGuard implements ApiHostGuard
{
    public const BASE_BLOCK_SECONDS = 60;

    public const MAX_BLOCK_SECONDS = 900;

    public const MAX_JITTER_SECONDS = 5.0;

    /** How long a probe may stay in flight before another request may take over (> total timeout). */
    public const PROBE_LEASE_SECONDS = 60;

    private const STATE_TTL_SECONDS = 3600;

    private const LOCK_TTL_SECONDS = 10.0;

    private const KEY_PREFIX = 'polkurier_sylius.api_guard.';

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly LockFactory $lockFactory,
        private readonly RateLimiterFactoryInterface $budget,
        private readonly ClockInterface $clock,
        private readonly Randomizer $randomizer = new Randomizer(),
    ) {
    }

    public function acquire(string $host, ApiOperation $operation, string $correlationId): GuardPermit
    {
        try {
            return $this->locked($host, function (array $state) use ($host, $operation, $correlationId): array {
                $now = $this->now();

                if ($state['blockedUntil'] > $now) {
                    throw $this->refusal($operation, $correlationId, $state['blockedUntil'] - $now);
                }

                $probe = $state['consecutiveRefusals'] > 0;
                if ($probe && null !== $state['probeLeaseUntil'] && $state['probeLeaseUntil'] > $now) {
                    throw $this->refusal($operation, $correlationId, $state['probeLeaseUntil'] - $now);
                }

                $limit = $this->budget->create(self::KEY_PREFIX . 'budget.' . $host)->consume();
                if (!$limit->isAccepted()) {
                    throw $this->refusal($operation, $correlationId, (float) $limit->getRetryAfter()->format('U.u') - microtime(true));
                }

                if ($probe) {
                    $state['probeLeaseUntil'] = $now + self::PROBE_LEASE_SECONDS;
                }

                return [$state, new GuardPermit($host, $probe)];
            });
        } catch (RateLimitedException $refusal) {
            throw $refusal;
        } catch (\Throwable) {
            throw new ConfigurationException($operation, $correlationId, ConfigurationProblem::GuardUnavailable);
        }
    }

    public function settle(GuardPermit $permit, GuardOutcome $outcome): void
    {
        $this->locked($permit->host, function (array $state) use ($permit, $outcome): array {
            $now = $this->now();

            switch ($outcome) {
                case GuardOutcome::Responded:
                    if ($permit->probe || 0 === $state['consecutiveRefusals']) {
                        $state = self::closedState();
                    }

                    break;
                case GuardOutcome::RateLimited:
                    if ($permit->probe || $state['blockedUntil'] <= $now) {
                        ++$state['consecutiveRefusals'];
                    }
                    $block = min(self::BASE_BLOCK_SECONDS * 2 ** ($state['consecutiveRefusals'] - 1), self::MAX_BLOCK_SECONDS)
                        + $this->randomizer->getFloat(0.0, self::MAX_JITTER_SECONDS);
                    $state['blockedUntil'] = max($state['blockedUntil'], $now + $block);
                    $state['probeLeaseUntil'] = null;

                    break;
                case GuardOutcome::NotSent:
                case GuardOutcome::NoResponse:
                    if ($permit->probe) {
                        $state['probeLeaseUntil'] = null;
                    }

                    break;
            }

            return [$state, null];
        });
    }

    /**
     * Runs a read-modify-write of the host state under the host lock.
     *
     * @template T
     *
     * @param callable(array{blockedUntil: float, consecutiveRefusals: int, probeLeaseUntil: float|null}): array{0: array{blockedUntil: float, consecutiveRefusals: int, probeLeaseUntil: float|null}, 1: T} $mutation
     *
     * @return T
     */
    private function locked(string $host, callable $mutation): mixed
    {
        $key = self::KEY_PREFIX . hash('sha256', $host);
        $lock = $this->lockFactory->createLock($key, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            $item = $this->pool->getItem($key);
            $state = self::readState($item->isHit() ? $item->get() : null);

            [$state, $result] = $mutation($state);

            $item->set($state);
            $item->expiresAfter(self::STATE_TTL_SECONDS);
            if (!$this->pool->save($item)) {
                throw new \RuntimeException('Could not persist the Polkurier API guard state.');
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{blockedUntil: float, consecutiveRefusals: int, probeLeaseUntil: float|null}
     */
    private static function readState(mixed $stored): array
    {
        if (!is_array($stored)) {
            return self::closedState();
        }

        $blockedUntil = $stored['blockedUntil'] ?? 0.0;
        $refusals = $stored['consecutiveRefusals'] ?? 0;
        $lease = $stored['probeLeaseUntil'] ?? null;

        return [
            'blockedUntil' => is_float($blockedUntil) || is_int($blockedUntil) ? (float) $blockedUntil : 0.0,
            'consecutiveRefusals' => is_int($refusals) && $refusals >= 0 ? $refusals : 0,
            'probeLeaseUntil' => is_float($lease) || is_int($lease) ? (float) $lease : null,
        ];
    }

    /**
     * @return array{blockedUntil: float, consecutiveRefusals: int, probeLeaseUntil: float|null}
     */
    private static function closedState(): array
    {
        return ['blockedUntil' => 0.0, 'consecutiveRefusals' => 0, 'probeLeaseUntil' => null];
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private function refusal(ApiOperation $operation, string $correlationId, float $waitSeconds): RateLimitedException
    {
        return new RateLimitedException(
            $operation,
            false,
            $correlationId,
            retryAfterSeconds: max(1, (int) ceil($waitSeconds)),
            refusedLocally: true,
        );
    }
}
