<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Carrier;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Carrier\PointRequirement;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;

/**
 * Derives, from the stored snapshots only, the per-account status of mapped services and the
 * snapshot summary of a channel (ADR-0008, decision 9; courier mappings: ADR-0011 P8). Never calls the API, so the admin grid and
 * the settings page can show it on every GET; snapshots are read once per channel and request
 * through ChannelCarrierCatalogs.
 *
 * @internal
 */
final class MappingStatuses
{
    public function __construct(
        private readonly ChannelCarrierCatalogs $catalogs,
        private readonly PointServiceRegistry $registry,
    ) {
    }

    /**
     * Status of a service mapped in a channel.
     *
     * @param string $channelCode channel of the mapping; only its own accounts are consulted
     * @param string $serviceCode   Polkurier service code stored in the mapping
     * @param bool   $requiresPoint `requires_point` of the mapping (false: courier mapping, ADR-0011 P8)
     */
    public function forService(string $channelCode, string $serviceCode, bool $requiresPoint = true): MappingServiceStatus
    {
        // The registry wins: a service it knows is a point mapping whatever the stored flag says.
        $requiresPoint = $this->registry->requiresPoint($serviceCode, $requiresPoint);
        $accounts = [];
        foreach ($this->catalogs->forChannel($channelCode) as $environment => $snapshot) {
            $environment = ApiEnvironment::from($environment);
            if (null === $snapshot) {
                $accounts[] = new AccountServiceStatus($environment, ServiceAvailability::Unverified);

                continue;
            }

            $carrier = $snapshot->find($serviceCode);
            $availability = match (true) {
                null === $carrier => ServiceAvailability::ServiceUnavailable,
                !$requiresPoint => PointRequirement::Required === $carrier->getRecipientPoint()
                    ? ServiceAvailability::RecipientPointRequired
                    : ServiceAvailability::Ok,
                PointRequirement::Required !== $carrier->getRecipientPoint() => ServiceAvailability::NoRecipientPoint,
                default => ServiceAvailability::Ok,
            };
            $accounts[] = new AccountServiceStatus(
                $environment,
                $availability,
                $snapshot->fetchedAt,
                $this->catalogs->isStale($snapshot),
                $snapshot->list->simulated,
            );
        }

        return new MappingServiceStatus($this->registry->providerFor($serviceCode), $accounts, $requiresPoint);
    }

    /**
     * Snapshot summary of each account of a channel, sandbox first.
     *
     * @return list<CarrierCatalogSummary>
     */
    public function summaries(string $channelCode): array
    {
        $summaries = [];
        foreach ($this->catalogs->forChannel($channelCode) as $environment => $snapshot) {
            $environment = ApiEnvironment::from($environment);
            if (null === $snapshot) {
                $summaries[] = new CarrierCatalogSummary($environment);

                continue;
            }

            $carriers = $snapshot->list->getCarriers();
            $pointServices = 0;
            $courierServices = 0;
            $capabilitiesReported = false;
            foreach ($carriers as $carrier) {
                if (null !== $this->registry->providerForCarrier($carrier)) {
                    ++$pointServices;
                }
                if ($this->registry->isCourierService($carrier)) {
                    ++$courierServices;
                }
                $capabilitiesReported = $capabilitiesReported || $carrier->getCapabilities()->reported;
            }
            $summaries[] = new CarrierCatalogSummary(
                $environment,
                $snapshot->fetchedAt,
                count($carriers),
                $pointServices,
                $this->catalogs->isStale($snapshot),
                $snapshot->list->simulated,
                $courierServices,
                [] !== $carriers && !$capabilitiesReported,
            );
        }

        return $summaries;
    }
}
