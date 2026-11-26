<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\Carrier\CarrierCatalogSummary;
use Polkurier\SyliusPlugin\Application\Carrier\MappingServiceStatus;
use Polkurier\SyliusPlugin\Application\Carrier\MappingStatuses;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShippingMethodMappingRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceNameLabels;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Data of the shipping method mapping pages and the carrier list card of the channel settings
 * (ADR-0008, decisions 9 to 11): the per-account service status (grid rows and the live form preview),
 * the lifecycle flags of each grid row, and the snapshot summary of a channel.
 *
 * Reads the database and the stored snapshots only, never the API. The detached flags come from one
 * query per request, the snapshots of a channel are read once per request (ChannelCarrierCatalogs).
 *
 * @internal
 */
final class ShippingMethodMappingRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var array<int, true>|null */
    private ?array $detachedIds = null;

    private ?ServiceNameLabels $serviceLabels = null;

    /**
     * @param ShippingMethodMappingRepositoryInterface<ShippingMethodMappingInterface> $mappingRepository
     */
    public function __construct(
        private readonly ShippingMethodMappingRepositoryInterface $mappingRepository,
        private readonly MappingStatuses $statuses,
    ) {
    }

    /**
     * Per-account status of the mapped service; null for an incomplete mapping (no channel code or service).
     */
    public function status(ShippingMethodMappingInterface $mapping): ?MappingServiceStatus
    {
        $channelCode = $mapping->getChannel()?->getCode();
        $serviceCode = $mapping->getServiceCode();
        if (null === $channelCode || null === $serviceCode) {
            return null;
        }

        return $this->statuses->forService($channelCode, $serviceCode, $mapping->requiresPoint());
    }

    /** Whether the mapped shipping method is no longer assigned to the mapping's channel. */
    public function isDetached(ShippingMethodMappingInterface $mapping): bool
    {
        $id = $mapping->getId();
        if (!is_int($id)) {
            return false;
        }

        $this->detachedIds ??= array_fill_keys($this->mappingRepository->findDetachedMappingIds(), true);

        return isset($this->detachedIds[$id]);
    }

    /**
     * Whether the grid shows the service code next to the name: the same name stands for another code among ALL
     * mappings (not just the page), so labels do not change between pages. One query per request.
     */
    public function serviceCodeShown(ShippingMethodMappingInterface $mapping): bool
    {
        $code = $mapping->getServiceCode();
        if (null === $code) {
            return false;
        }

        $this->serviceLabels ??= ServiceNameLabels::forList(array_map(
            static fn (array $service): array => [$service['code'], $service['name']],
            $this->mappingRepository->findDistinctServices(),
        ));

        return $this->serviceLabels->showsCode($code, $mapping->getServiceName());
    }

    /** Drops the per-request memos, so a long-running worker does not serve stale grid data. */
    public function reset(): void
    {
        $this->detachedIds = null;
        $this->serviceLabels = null;
    }

    /**
     * Snapshot summary of each account of the channel, sandbox first; empty without a channel code.
     *
     * @return list<CarrierCatalogSummary>
     */
    public function catalogSummaries(?ChannelInterface $channel): array
    {
        $channelCode = $channel?->getCode();

        return null === $channelCode ? [] : $this->statuses->summaries($channelCode);
    }
}
