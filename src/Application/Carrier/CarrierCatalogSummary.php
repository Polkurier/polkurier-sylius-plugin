<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * What the channel settings page tells about the stored carrier list of one account: when it was
 * fetched, how many services it holds and whether it is stale or simulated. Carries no carrier data.
 *
 * @internal
 */
final class CarrierCatalogSummary
{
    /**
     * @param \DateTimeImmutable|null $fetchedAt    null when the account has no snapshot
     * @param int                     $serviceCount services in the snapshot
     * @param int                     $pointServices      services the mapping form offers (recipient point and known widget provider)
     * @param int                     $courierServices    courier services the mapping form offers (ADR-0011 P8)
     * @param bool                    $capabilitiesMissing the snapshot was fetched before service capabilities were stored,
     *                                                     so courier services and capabilities appear only after fetching again
     */
    public function __construct(
        public readonly ApiEnvironment $environment,
        public readonly ?\DateTimeImmutable $fetchedAt = null,
        public readonly int $serviceCount = 0,
        public readonly int $pointServices = 0,
        public readonly bool $stale = false,
        public readonly bool $simulated = false,
        public readonly int $courierServices = 0,
        public readonly bool $capabilitiesMissing = false,
    ) {
    }

    public function hasSnapshot(): bool
    {
        return null !== $this->fetchedAt;
    }
}
