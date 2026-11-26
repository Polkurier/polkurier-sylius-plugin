<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\CarrierCatalog;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Carrier\InvalidCarrierException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Stores and reads the carrier list of each Polkurier account (ADR-0008, decisions 6 and 7).
 *
 * refresh() is the only place where the plugin fetches the carrier list, and is meant to be called
 * from an explicit admin action; find() never touches the API, so pages and validators can use it on
 * any request. Entries live in a PSR-6 pool under a key made of the schema version, the transport
 * and a fingerprint of the account (environment, API URL, login): changed credentials or a different
 * transport see their own entry, so a simulated list never shows up under the `http` transport.
 * Entries expire after RETENTION_SECONDS; a snapshot older than `stale_after` is still returned and
 * the caller decides how to present its age. A failed fetch leaves the previous snapshot untouched.
 *
 * @internal
 */
final class CarrierCatalogSnapshots
{
    /**
     * Bumped whenever the stored array shape changes incompatibly, so old entries are simply not found.
     * New optional fields (e.g. `capabilities`, ADR-0011 D10) are read tolerantly by Carrier::fromArray()
     * and do not bump it: an older entry without them stays valid and reads as "unknown".
     */
    public const SCHEMA_VERSION = 1;

    public const RETENTION_SECONDS = 30 * 86400;

    /**
     * @param string $transport         configured transport name (`mock` or `http`)
     * @param int    $staleAfterSeconds age from which a snapshot counts as stale
     */
    public function __construct(
        private readonly CarrierCatalog $catalog,
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface $clock,
        private readonly string $transport,
        private readonly int $staleAfterSeconds,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Fetches the account's carrier list from the API and stores it as the account's snapshot.
     *
     * @param ApiProfile $profile account and endpoint of a concrete channel and environment, active or not
     *
     * @return CarrierCatalogRefresh the stored snapshot; an empty answer does not replace a non-empty snapshot
     *
     * @throws PolkurierApiException          when the API call fails; nothing is stored
     * @throws CarrierCatalogStorageException when the pool refuses the new snapshot
     */
    public function refresh(ApiProfile $profile): CarrierCatalogRefresh
    {
        $list = $this->catalog->listCarriers($profile);
        $previous = $this->find($profile);

        if ([] === $list->getCarriers() && null !== $previous && [] !== $previous->list->getCarriers()) {
            $this->logger->warning('Polkurier returned an empty carrier list; the previous snapshot was kept.', self::context($profile));

            return new CarrierCatalogRefresh($previous, true);
        }

        $snapshot = new CarrierCatalogSnapshot($list, $this->clock->now());
        $item = $this->pool->getItem($this->key($profile));
        $item->set($snapshot->toArray());
        $item->expiresAfter(self::RETENTION_SECONDS);
        if (!$this->pool->save($item)) {
            $this->logger->error('Could not store the Polkurier carrier list snapshot.', self::context($profile));

            throw CarrierCatalogStorageException::saveFailed();
        }

        return new CarrierCatalogRefresh($snapshot);
    }

    /**
     * The stored snapshot of the account, or null when it was never fetched, expired or is unreadable.
     *
     * Never calls the API.
     */
    public function find(ApiProfile $profile): ?CarrierCatalogSnapshot
    {
        try {
            $item = $this->pool->getItem($this->key($profile));
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the Polkurier carrier list snapshot.', self::context($profile) + ['cache_exception' => $error::class]);

            return null;
        }
        if (!$item->isHit()) {
            return null;
        }

        $data = $item->get();

        try {
            return is_array($data) ? CarrierCatalogSnapshot::fromArray($data) : throw InvalidCarrierException::forField('snapshot');
        } catch (InvalidCarrierException) {
            $this->logger->warning('Ignored an unreadable Polkurier carrier list snapshot.', self::context($profile));

            return null;
        }
    }

    /** Whether the snapshot is old enough that the admin should refresh it. */
    public function isStale(CarrierCatalogSnapshot $snapshot): bool
    {
        return $snapshot->isStaleAt($this->clock->now(), $this->staleAfterSeconds);
    }

    private function key(ApiProfile $profile): string
    {
        $account = hash('sha256', implode("\0", [$profile->getEnvironment()->value, $profile->getApiUrl(), $profile->getLogin()]));

        return sprintf('polkurier_sylius.carrier_catalog.v%d.%s.%s', self::SCHEMA_VERSION, $this->transport, $account);
    }

    /**
     * @return array<string, string>
     */
    private static function context(ApiProfile $profile): array
    {
        return ['host' => $profile->getHost(), 'environment' => $profile->getEnvironment()->value];
    }
}
