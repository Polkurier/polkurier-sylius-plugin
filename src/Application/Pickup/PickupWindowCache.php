<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\PickupPoint\AccountCacheKey;
use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupWindowsResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Local cache of pickup windows per account and query (ADR-0011 P10, decision 7).
 *
 * Keys come from AccountCacheKey (transport, environment, API URL, login) plus a hash of the query, so two
 * channels or accounts never share an entry and no postcode appears in a key. An unreadable entry is a
 * miss; a pool failure is a miss on read and ignored on write.
 *
 * Also keeps a short-lived failure marker per account and query (ADR-0014 W7a, PK-D5): after a failed fetch the
 * draft page does not fetch automatically again for FAILURE_COOLDOWN_SECONDS, so a query the service keeps refusing
 * does not cost a call on every page view. The marker holds no data; a successful store() removes it.
 *
 * Every swallowed pool failure is logged as a warning with the exception class only, never its message.
 *
 * @internal
 */
final class PickupWindowCache
{
    public const CACHE_SECONDS = 1800;

    /** How long a failed fetch suppresses the automatic fetch of the same account and query. */
    public const FAILURE_COOLDOWN_SECONDS = 300;

    private const CACHE_PREFIX = 'polkurier_sylius.pickup_windows.v1';

    private const FAILURE_PREFIX = 'polkurier_sylius.pickup_windows_failed.v1';

    /**
     * @param string $transport configured transport name (`mock` or `http`)
     * @param LoggerInterface $logger    receives a warning for each swallowed cache failure
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly string $transport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** The cached windows for the query, or null on a miss. */
    public function find(ApiProfile $profile, PickupWindowQuery $query): ?PickupWindowsResult
    {
        try {
            $item = $this->pool->getItem($this->key(self::CACHE_PREFIX, $profile, $query));

            return $item->isHit() ? PickupWindowsResult::fromArray($item->get()) : null;
        } catch (\Throwable $error) {
            // An unreadable entry or a failing pool only costs a new API call.
            $this->logger->warning('Could not read a cached Polkurier pickup window list.', ['cache_exception' => $error::class]);

            return null;
        }
    }

    /** Stores the windows for CACHE_SECONDS and removes the failure marker of the query. */
    public function store(ApiProfile $profile, PickupWindowQuery $query, PickupWindowsResult $windows): void
    {
        try {
            $item = $this->pool->getItem($this->key(self::CACHE_PREFIX, $profile, $query));
            $item->set($windows->toArray());
            $item->expiresAfter(self::CACHE_SECONDS);
            $this->pool->save($item);
            $this->pool->deleteItem($this->key(self::FAILURE_PREFIX, $profile, $query));
        } catch (\Throwable $error) {
            // The windows were fetched; a lost entry only costs a later API call.
            $this->logger->warning('Could not cache the Polkurier pickup windows.', ['cache_exception' => $error::class]);
        }
    }

    /** Records that fetching the windows for the query failed; it suppresses the automatic fetch for FAILURE_COOLDOWN_SECONDS. */
    public function markFailed(ApiProfile $profile, PickupWindowQuery $query): void
    {
        try {
            $item = $this->pool->getItem($this->key(self::FAILURE_PREFIX, $profile, $query));
            $item->set(true);
            $item->expiresAfter(self::FAILURE_COOLDOWN_SECONDS);
            $this->pool->save($item);
        } catch (\Throwable $error) {
            // A lost marker only costs one more automatic call.
            $this->logger->warning('Could not record the Polkurier pickup window failure marker.', ['cache_exception' => $error::class]);
        }
    }

    /**
     * Whether a fetch for the query failed within the last FAILURE_COOLDOWN_SECONDS.
     *
     * True when the pool fails: without a working cache neither the windows nor the cooldown can be kept, so the
     * automatic fetch would call the API on every page view. Failing closed leaves only the explicit button.
     */
    public function recentlyFailed(ApiProfile $profile, PickupWindowQuery $query): bool
    {
        try {
            return $this->pool->getItem($this->key(self::FAILURE_PREFIX, $profile, $query))->isHit();
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the Polkurier pickup window failure marker.', ['cache_exception' => $error::class]);

            return true;
        }
    }

    private function key(string $prefix, ApiProfile $profile, PickupWindowQuery $query): string
    {
        return AccountCacheKey::for($prefix, $this->transport, $profile, [PickupFingerprint::of($query)]);
    }
}
