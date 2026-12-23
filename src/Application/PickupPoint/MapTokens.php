<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\CheckoutClientLimiter;
use Polkurier\SyliusPlugin\Application\Port\MapTokenIssuer;
use Polkurier\SyliusPlugin\Application\Port\Result\MapToken;
use Polkurier\SyliusPlugin\Application\Port\ShopApiBudget;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Hands out the map widget token of an account, issuing a new one at most every TOKEN_SECONDS
 * (ADR-0009, decision 8).
 *
 * Called only from the explicit "open map" actions of the checkout and of the admin shipment draft
 * (ADR-0012). The service issues tokens valid for 4 hours; one is reused for 3 hours per transport
 * and account, so every customer and administrator of a channel shares it and the API sees a call
 * every few hours instead of one per page view. After a failed issue the account pauses for
 * COOLDOWN_SECONDS without calling the API, so a broken account or a flood of clicks does not burn
 * the installation's budget. In the checkout an issue counts against the client's allowance
 * (CheckoutClientLimiter) and the account's and shop's API budget, like a point lookup; the admin
 * instance (`polkurier_sylius.map_tokens.admin`) has neither, because an administrator's click is
 * not shop traffic, but it shares the cached token and the pause. The token sits in the cache pool
 * (it is meant for browsers anyway) but never in logs.
 *
 * @internal
 */
final class MapTokens
{
    public const TOKEN_SECONDS = 3 * 3600;

    public const COOLDOWN_SECONDS = 30;

    private const TOKEN_PREFIX = 'polkurier_sylius.map_token.v1';

    private const FAILURE_PREFIX = 'polkurier_sylius.map_token_failure.v1';

    /**
     * @param CheckoutClientLimiter|null $clientLimiter allowance of the current client; null: no client limit (admin)
     * @param ShopApiBudget|null         $budget        account's and shop's API budget; null: no budget (admin)
     * @param string                     $transport     configured transport name (`mock` or `http`)
     */
    public function __construct(
        private readonly MapTokenIssuer $issuer,
        private readonly ?CheckoutClientLimiter $clientLimiter,
        private readonly ?ShopApiBudget $budget,
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface $clock,
        private readonly string $transport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The account's current map token, issuing one when none is cached or it is too old.
     *
     * @param ApiProfile $profile account of the channel's active environment
     *
     * @throws CheckoutCallRefusedException when the account is pausing after a failure, the client's
     *                                      allowance or the account's or shop's API budget (where these
     *                                      apply) is used up; nothing was sent
     * @throws PolkurierApiException        categorized and sanitized failure of the issue; starts the pause
     */
    public function issue(ApiProfile $profile): MapToken
    {
        $now = $this->clock->now()->getTimestamp();
        $tokenKey = AccountCacheKey::for(self::TOKEN_PREFIX, $this->transport, $profile);
        $failureKey = AccountCacheKey::for(self::FAILURE_PREFIX, $this->transport, $profile);

        $cached = $this->read($tokenKey);
        if (is_array($cached) && is_string($cached['token'] ?? null) && is_bool($cached['simulated'] ?? null) &&
            is_int($cached['issued_at'] ?? null) && $now - $cached['issued_at'] < self::TOKEN_SECONDS &&
            MapToken::isWellFormed($cached['token'])) {
            return new MapToken($cached['token'], $cached['simulated']);
        }

        $failedAt = $this->read($failureKey);
        if (is_int($failedAt) && $now - $failedAt < self::COOLDOWN_SECONDS) {
            throw CheckoutCallRefusedException::coolingDown();
        }

        if (null !== $this->clientLimiter && !$this->clientLimiter->tryConsume()) {
            throw CheckoutCallRefusedException::clientLimitReached();
        }
        if (null !== $this->budget && !$this->budget->tryConsume(AccountCacheKey::scope($this->transport, $profile))) {
            throw CheckoutCallRefusedException::shopBudgetExhausted();
        }

        try {
            $token = $this->issuer->issueToken($profile);
        } catch (PolkurierApiException $failure) {
            $this->write($failureKey, $now, self::COOLDOWN_SECONDS);

            throw $failure;
        }

        $this->write($tokenKey, ['token' => $token->getToken(), 'simulated' => $token->simulated, 'issued_at' => $now], self::TOKEN_SECONDS);

        return $token;
    }

    private function read(string $key): mixed
    {
        try {
            $item = $this->pool->getItem($key);

            return $item->isHit() ? $item->get() : null;
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the cached Polkurier map token state.', ['cache_exception' => $error::class]);

            return null;
        }
    }

    private function write(string $key, mixed $value, int $ttl): void
    {
        try {
            $item = $this->pool->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);
            $this->pool->save($item);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not cache the Polkurier map token state.', ['cache_exception' => $error::class]);
        }
    }
}
