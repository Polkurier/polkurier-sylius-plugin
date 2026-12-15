<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Polkurier\SyliusPlugin\Application\Port\ApiHostGuardInspector;
use Polkurier\SyliusPlugin\Application\Port\HostGuardState;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Random\Randomizer;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * ApiHostGuard keeping per-host state in a PSR-6 pool, mutated under a Symfony lock.
 *
 * Breaker rules (constants from the API contract, not configuration):
 * - after a rate-limit refusal the host is blocked for 60 s, doubled for every consecutive refusal
 *   up to 900 s, plus a positive jitter so several installations behind one IP do not return in
 *   lock-step;
 * - a Retry-After sent with the refusal lengthens the block to max(backoff, Retry-After) + jitter; it is
 *   bounded by MAX_RETRY_AFTER_SECONDS (matches the cap of WireValueSanitizer) and never shortens the backoff;
 * - when the block expires exactly one probe request is let through; its answer closes the breaker,
 *   another refusal reopens it with a longer block;
 * - answers to ordinary requests do not close an open breaker (they may predate the block).
 *
 * The local budget (sliding window, default 250 per 60 s) uses Symfony RateLimiter on the same pool
 * and is consumed inside the lock. Exhausting it refuses locally without opening the breaker.
 * Pool, lock factory, clock and randomizer are injected; any store failure refuses the call
 * (fail closed), because a request sent during a block would extend it.
 *
 * The host lock is awaited for at most MAX_LOCK_WAIT_SECONDS, polling without blocking and sleeping on the
 * injected clock (so tests with a MockClock never really sleep). A lock still held after that refuses the
 * call as "guard unavailable" before any request is sent: an unbounded wait after the submission claim
 * could push the real create_order past ShipmentRecord::STALE_AFTER_SECONDS, where a live submission would
 * read as dead and could be sent again. Failures are logged with the exception class only, never its
 * message (store errors may echo DSNs or keys).
 *
 * As ApiHostGuardInspector it reads the stored state without the lock and without writing (R8 S6 diagnostics).
 *
 * @internal
 */
final class CacheApiHostGuard implements ApiHostGuard, ApiHostGuardInspector
{
    public const BASE_BLOCK_SECONDS = 60;

    public const MAX_BLOCK_SECONDS = 900;

    public const MAX_JITTER_SECONDS = 5.0;

    /** How long a probe may stay in flight before another request may take over (> total timeout). */
    public const PROBE_LEASE_SECONDS = 60;

    /** Upper bound of a server-requested block; larger Retry-After values are cut to it. */
    public const MAX_RETRY_AFTER_SECONDS = 3600;

    /** Stored state must outlive the longest block (cap + jitter), otherwise the block would silently vanish. */
    public const STATE_TTL_SECONDS = 2 * self::MAX_RETRY_AFTER_SECONDS;

    /**
     * Longest wait for the host lock, in seconds, on each of acquire() and settle().
     *
     * The critical section is a few cache reads and writes (milliseconds), so a lock held for seconds means a
     * stuck or overloaded store rather than a queue; waiting longer would not help. 3 s keeps the worst case of
     * one submission (2 waits + the largest accepted timeouts.total) far below the stale-claim window and the
     * probe lease, and keeps the extra checkout latency acceptable. Pinned by SubmissionTimeoutInvariantTest.
     */
    public const MAX_LOCK_WAIT_SECONDS = 3.0;

    /** Pause between two non-blocking attempts to take the host lock. */
    private const LOCK_POLL_SECONDS = 0.05;

    private const LOCK_TTL_SECONDS = 10.0;

    private const KEY_PREFIX = 'polkurier_sylius.api_guard.';

    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly LockFactory $lockFactory,
        private readonly RateLimiterFactoryInterface $budget,
        private readonly ClockInterface $clock,
        private readonly Randomizer $randomizer = new Randomizer(),
        private readonly LoggerInterface $logger = new NullLogger(),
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
                    // microtime(true) is deliberate: RateLimit::getRetryAfter() is computed by Symfony RateLimiter from the wall clock
                    // (SlidingWindowLimiter uses microtime(true)), which knows nothing of the injected clock; subtracting
                    // $now here would mix two time bases.
                    throw $this->refusal($operation, $correlationId, (float) $limit->getRetryAfter()->format('U.u') - microtime(true));
                }

                if ($probe) {
                    $state['probeLeaseUntil'] = $now + self::PROBE_LEASE_SECONDS;
                }

                return [$state, new GuardPermit($host, $probe)];
            });
        } catch (RateLimitedException $refusal) {
            throw $refusal;
        } catch (\Throwable $error) {
            $this->logger->warning('Polkurier API host guard unavailable; the call is refused before sending.', [
                'correlation_id' => $correlationId,
                'operation' => $operation->value,
                'guard_exception' => $error::class,
            ]);

            throw new ConfigurationException($operation, $correlationId, ConfigurationProblem::GuardUnavailable);
        }
    }

    public function settle(GuardPermit $permit, GuardOutcome $outcome, ?int $retryAfterSeconds = null): void
    {
        $this->locked($permit->host, function (array $state) use ($permit, $outcome, $retryAfterSeconds): array {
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
                    $backoff = min(self::BASE_BLOCK_SECONDS * 2 ** ($state['consecutiveRefusals'] - 1), self::MAX_BLOCK_SECONDS);
                    $requested = null !== $retryAfterSeconds && $retryAfterSeconds > 0 ? min($retryAfterSeconds, self::MAX_RETRY_AFTER_SECONDS) : 0;
                    $block = max($backoff, $requested)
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

    public function inspect(string $host): HostGuardState
    {
        try {
            $item = $this->pool->getItem(self::key($host));
            $state = self::readState($item->isHit() ? $item->get() : null);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the Polkurier API host guard state; reporting the host as closed.', [
                'guard_exception' => $error::class,
            ]);

            return new HostGuardState(null, 0);
        }

        $blockedUntil = null;
        if ($state['blockedUntil'] > $this->now()) {
            $at = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $state['blockedUntil']));
            $blockedUntil = false === $at ? null : $at->setTimezone($this->clock->now()->getTimezone());
        }

        return new HostGuardState($blockedUntil, $state['consecutiveRefusals']);
    }

    /**
     * Runs a read-modify-write of the host state under the host lock. Throws LockConflictedException when the
     * lock is not free within MAX_LOCK_WAIT_SECONDS, and passes on whatever the mutation or the store throws.
     *
     * @template T
     *
     * @param callable(array{blockedUntil: float, consecutiveRefusals: int, probeLeaseUntil: float|null}): array{0: array{blockedUntil: float, consecutiveRefusals: int, probeLeaseUntil: float|null}, 1: T} $mutation
     *
     * @return T
     */
    private function locked(string $host, callable $mutation): mixed
    {
        $key = self::key($host);
        $lock = $this->lockFactory->createLock($key, self::LOCK_TTL_SECONDS);
        $this->acquireWithinLimit($lock);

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
     * Takes the lock by polling non-blocking attempts until MAX_LOCK_WAIT_SECONDS have passed on the clock.
     *
     * @throws LockConflictedException when the lock is still held by someone else at the deadline
     */
    private function acquireWithinLimit(LockInterface $lock): void
    {
        $deadline = $this->now() + self::MAX_LOCK_WAIT_SECONDS;

        while (!$lock->acquire(false)) {
            $remaining = $deadline - $this->now();
            if ($remaining <= 0.0) {
                throw new LockConflictedException('The Polkurier API host guard lock was not released in time.');
            }

            $this->clock->sleep(min(self::LOCK_POLL_SECONDS, $remaining));
        }
    }

    /** Pool and lock key of a host's state; hashed, so any host string is a valid PSR-6 key. */
    private static function key(string $host): string
    {
        return self::KEY_PREFIX . hash('sha256', $host);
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
