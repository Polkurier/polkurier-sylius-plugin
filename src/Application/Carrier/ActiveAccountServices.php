<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ActiveServiceCatalog;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Result\CatalogService;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;

/**
 * Answers the shipment draft which carrier list entry the channel's ACTIVE account has for a service
 * (ADR-0011 P8): application adapter of the ActiveServiceCatalog port, built on the stored snapshots of
 * ChannelCarrierCatalogs.
 *
 * Only the active environment's snapshot is consulted; the other account never stands in for it, and
 * one channel's snapshot is never used for another. Never calls the API. The active environment is
 * remembered per channel until reset() (tagged kernel.reset), so a draft with several checks reads the
 * profile store once.
 *
 * @internal
 */
final class ActiveAccountServices implements ActiveServiceCatalog
{
    /** @var array<string, ApiEnvironment|null> */
    private array $activeEnvironments = [];

    public function __construct(
        private readonly ApiProfileProvider $profiles,
        private readonly ChannelCarrierCatalogs $catalogs,
    ) {
    }

    /**
     * @param string $channelCode channel of the order
     * @param string $serviceCode service of the draft
     */
    public function find(string $channelCode, string $serviceCode): CatalogService
    {
        $environment = $this->activeEnvironment($channelCode);
        $snapshot = null === $environment ? null : ($this->catalogs->forChannel($channelCode)[$environment->value] ?? null);
        if (null === $snapshot) {
            return CatalogService::noSnapshot($environment);
        }

        $stale = $this->catalogs->isStale($snapshot);
        $carrier = $snapshot->find($serviceCode);

        return null === $carrier
            ? CatalogService::notOffered($stale, $environment)
            : CatalogService::offered($carrier, $stale, $environment);
    }

    /**
     * Every service the channel's ACTIVE account lists in its stored snapshot, for the service choice of a shipment draft
     * (ADR-0014 W6-D5). The other account never contributes, so a sandbox service is not offered while production is
     * active, and one channel's snapshot is never used for another. Never calls the API.
     *
     * @param string $channelCode channel of the order
     *
     * @return list<Carrier> the snapshot's entries in its order; [] without an active environment or snapshot
     */
    public function offeredCarriers(string $channelCode): array
    {
        $environment = $this->activeEnvironment($channelCode);
        $snapshot = null === $environment ? null : ($this->catalogs->forChannel($channelCode)[$environment->value] ?? null);

        return $snapshot?->list->getCarriers() ?? [];
    }

    /** Forgets the remembered environments, e.g. between requests of a long-running worker. */
    public function reset(): void
    {
        $this->activeEnvironments = [];
    }

    private function activeEnvironment(string $channelCode): ?ApiEnvironment
    {
        if (!array_key_exists($channelCode, $this->activeEnvironments)) {
            try {
                $this->activeEnvironments[$channelCode] = $this->profiles->getActiveEnvironment($channelCode);
            } catch (PolkurierApiException) {
                $this->activeEnvironments[$channelCode] = null;
            }
        }

        return $this->activeEnvironments[$channelCode];
    }
}
