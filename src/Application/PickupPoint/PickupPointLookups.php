<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\PickupPoint;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\CheckoutClientLimiter;
use Polkurier\SyliusPlugin\Application\Port\PickupPointDirectory;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupResult;
use Polkurier\SyliusPlugin\Application\Port\ShopApiBudget;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Confirms pickup points chosen in the checkout, with a short cache of found and unknown points
 * (ADR-0009, decisions 3, 4 and 14; security audit M-1).
 *
 * Called only from the explicit "select point" action of the checkout, never while rendering or
 * validating. A found point is kept for CACHE_SECONDS per transport, account, provider and id, so a
 * customer clicking the same point again (or many customers choosing a popular locker) costs one API
 * call. A "not found" answer is kept under the same key for the configured negative TTL (0 disables),
 * so repeating a made-up id does not reach the API again; rejected answers and failures are never
 * cached. Malformed requests are refused before the cache and the API. A real API call first takes one
 * unit of the client's allowance (CheckoutClientLimiter), then of the account's and the shop's API
 * budget. After a network failure or timeout the account pauses for COOLDOWN_SECONDS without calling the
 * API (like MapTokens), so a slow API is not hammered by every click of every customer; the pause is
 * checked before the limiters, so a refused call burns no allowance or budget. The cache does not keep
 * whether a point accepts parcels from senders (`acceptsParcels`), so its results must never confirm a
 * sender's drop-off point (ADR-0037 N8); ConfirmSenderPoint asks the uncached admin directory.
 *
 * @internal
 */
final class PickupPointLookups
{
    public const CACHE_SECONDS = 900;

    /** Upper bound of the negative cache TTL; a "not found" answer is never kept longer than a found point. */
    public const MAX_NEGATIVE_CACHE_SECONDS = self::CACHE_SECONDS;

    /** Seconds an account pauses its point lookups after a network failure or timeout. */
    public const COOLDOWN_SECONDS = MapTokens::COOLDOWN_SECONDS;

    private const CACHE_PREFIX = 'polkurier_sylius.pickup_point.v1';

    private const FAILURE_PREFIX = 'polkurier_sylius.pickup_point_failure.v1';

    private const OUTCOME_FOUND = 'found';

    private const OUTCOME_NOT_FOUND = 'not_found';

    /**
     * @param string $transport        configured transport name (`mock` or `http`)
     * @param int    $negativeCacheTtl seconds a "not found" answer is kept; 0 disables the negative cache
     */
    public function __construct(
        private readonly PickupPointDirectory $directory,
        private readonly CheckoutClientLimiter $clientLimiter,
        private readonly ShopApiBudget $budget,
        private readonly CacheItemPoolInterface $pool,
        private readonly string $transport,
        private readonly int $negativeCacheTtl,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Looks a point up, from the cache when it was confirmed recently.
     *
     * @param ApiProfile $profile  account of the channel's active environment
     * @param string     $provider map widget provider required by the shipment's method
     * @param string     $pointId  point id sent by the browser (untrusted)
     *
     * @throws CheckoutCallRefusedException when the account is pausing after a network failure, the
     *                                      client's allowance or the account's or shop's API budget is
     *                                      used up; nothing was sent
     * @throws PolkurierApiException        categorized and sanitized failure of the lookup
     */
    public function confirm(ApiProfile $profile, string $provider, string $pointId): PickupPointLookupResult
    {
        if (!in_array($provider, PointServiceRegistry::PROVIDERS, true) || !PickupPoint::isValidId($pointId)) {
            return PickupPointLookupResult::rejected(ApiTransport::isSimulated($this->transport));
        }

        $key = AccountCacheKey::for(self::CACHE_PREFIX, $this->transport, $profile, [$provider, $pointId]);
        $cached = $this->read($key);
        if (null !== $cached) {
            return $cached;
        }

        $failureKey = AccountCacheKey::for(self::FAILURE_PREFIX, $this->transport, $profile);
        if ($this->isCoolingDown($failureKey)) {
            throw CheckoutCallRefusedException::coolingDown();
        }

        if (!$this->clientLimiter->tryConsume()) {
            throw CheckoutCallRefusedException::clientLimitReached();
        }
        if (!$this->budget->tryConsume(AccountCacheKey::scope($this->transport, $profile))) {
            throw CheckoutCallRefusedException::shopBudgetExhausted();
        }

        try {
            $result = $this->directory->findPoint($profile, $provider, $pointId);
        } catch (TransportException $failure) {
            if (TransportFailureKind::Network === $failure->getKind()) {
                $this->write($failureKey, ['failed' => true], self::COOLDOWN_SECONDS);
            }

            throw $failure;
        }
        if (PickupPointLookupOutcome::Found === $result->outcome && null !== $result->point) {
            $this->write($key, self::toArray($result->point, $result->simulated), self::CACHE_SECONDS);
        } elseif (PickupPointLookupOutcome::NotFound === $result->outcome && $this->negativeCacheTtl > 0) {
            $this->write($key, ['outcome' => self::OUTCOME_NOT_FOUND, 'simulated' => $result->simulated], min($this->negativeCacheTtl, self::MAX_NEGATIVE_CACHE_SECONDS));
        }

        return $result;
    }

    private function isCoolingDown(string $failureKey): bool
    {
        try {
            return $this->pool->getItem($failureKey)->isHit();
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the Polkurier pickup point pause.', ['cache_exception' => $error::class]);

            return false;
        }
    }

    private function read(string $key): ?PickupPointLookupResult
    {
        try {
            $item = $this->pool->getItem($key);
            $data = $item->isHit() ? $item->get() : null;

            return is_array($data) ? self::fromArray($data) : null;
        } catch (InvalidPickupPointException) {
            $this->logger->warning('Ignored an unreadable cached Polkurier pickup point.');
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read a cached Polkurier pickup point.', ['cache_exception' => $error::class]);
        }

        return null;
    }

    /**
     * @param array<string, string|bool> $entry
     */
    private function write(string $key, array $entry, int $ttl): void
    {
        try {
            $item = $this->pool->getItem($key);
            $item->set($entry);
            $item->expiresAfter($ttl);
            $this->pool->save($item);
        } catch (\Throwable $error) {
            // The answer itself is valid; a lost cache entry only costs a later API call.
            $this->logger->warning('Could not cache a Polkurier pickup point.', ['cache_exception' => $error::class]);
        }
    }

    /**
     * @return array<string, string|bool>
     */
    private static function toArray(PickupPoint $point, bool $simulated): array
    {
        return [
            'outcome' => self::OUTCOME_FOUND,
            'provider' => $point->getProvider(),
            'id' => $point->getId(),
            'name' => $point->getName(),
            'street' => $point->getStreet(),
            'city' => $point->getCity(),
            'postcode' => $point->getPostcode(),
            'country' => $point->getCountryCode(),
            'cod' => $point->acceptsCashOnDelivery(),
            'simulated' => $simulated,
        ];
    }

    /**
     * @param array<mixed> $data
     *
     * @throws InvalidPickupPointException when the entry holds neither a valid point nor a "not found" answer
     */
    private static function fromArray(array $data): PickupPointLookupResult
    {
        // Entries written before the negative cache carry no outcome; they can only be found points.
        $outcome = $data['outcome'] ?? self::OUTCOME_FOUND;
        if (self::OUTCOME_NOT_FOUND === $outcome) {
            return is_bool($data['simulated'] ?? null)
                ? PickupPointLookupResult::notFound($data['simulated'])
                : throw InvalidPickupPointException::forField('simulated');
        }
        if (self::OUTCOME_FOUND !== $outcome) {
            throw InvalidPickupPointException::forField('outcome');
        }

        $text = static fn (string $field): string => is_string($data[$field] ?? null) ? $data[$field] : throw InvalidPickupPointException::forField($field);
        $flag = static fn (string $field): bool => is_bool($data[$field] ?? null) ? $data[$field] : throw InvalidPickupPointException::forField($field);

        $point = new PickupPoint(
            $text('provider'),
            $text('id'),
            $text('name'),
            $text('street'),
            $text('city'),
            $text('postcode'),
            $text('country'),
            $flag('cod'),
        );

        return PickupPointLookupResult::found($point, $flag('simulated'));
    }
}
