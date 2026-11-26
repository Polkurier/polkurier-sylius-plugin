<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Stored carrier list snapshots of both accounts of a channel (ADR-0008, decisions 3 and 6).
 *
 * The read side shared by the mapping form, the mapping statuses and the channel settings page.
 * Never calls the API; an account without a usable profile has no snapshot. Results are kept per
 * channel until reset() (tagged kernel.reset), so a grid page with many mappings of one channel
 * reads its profiles and snapshots once.
 *
 * @internal
 */
final class ChannelCarrierCatalogs
{
    /** @var array<string, array<string, CarrierCatalogSnapshot|null>> */
    private array $byChannel = [];

    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly CarrierCatalogSnapshots $snapshots,
    ) {
    }

    /**
     * @param string $channelCode channel whose accounts are read
     *
     * @return array<string, CarrierCatalogSnapshot|null> snapshot per environment value (`sandbox`, `production`), null when missing
     */
    public function forChannel(string $channelCode): array
    {
        if (!isset($this->byChannel[$channelCode])) {
            $snapshots = [];
            foreach (ApiEnvironment::cases() as $environment) {
                try {
                    $snapshots[$environment->value] = $this->snapshots->find($this->profileProvider->getProfile($channelCode, $environment));
                } catch (PolkurierApiException) {
                    $snapshots[$environment->value] = null;
                }
            }
            $this->byChannel[$channelCode] = $snapshots;
        }

        return $this->byChannel[$channelCode];
    }

    /** Whether the snapshot is old enough that the admin should fetch the list again. */
    public function isStale(CarrierCatalogSnapshot $snapshot): bool
    {
        return $this->snapshots->isStale($snapshot);
    }

    /** Forgets the snapshots read so far, e.g. between requests of a long-running worker. */
    public function reset(): void
    {
        $this->byChannel = [];
    }
}
