<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of shipping method mappings for the shop checkout and the admin panel (ADR-0008, decision 9).
 *
 * @template T of ShippingMethodMappingInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface ShippingMethodMappingRepositoryInterface extends RepositoryInterface
{
    /**
     * The mapping of a shipping method in a channel, loaded in a single query; never calls the API.
     *
     * @return ShippingMethodMappingInterface|null null when the method has no Polkurier mapping in
     *                                             that channel (it needs no pickup point there); whether a
     *                                             mapped method needs one is decided by PointMethodResolver
     *                                             from the service code and the mapping's `requires_point`
     */
    public function findOneByChannelAndShippingMethodCodes(string $channelCode, string $shippingMethodCode): ?ShippingMethodMappingInterface;

    /**
     * Service code and `requires_point` of every shipping method mapping of one channel, keyed by shipping
     * method code, read in one query without hydrating entities. The checkout's PointMethodResolver asks for
     * the whole channel once per request instead of once per method (audit PERF-14). Like the entity lookup it
     * does not filter detached mappings.
     *
     * @param string $channelCode code of the order's channel
     *
     * @return array<string, array{service_code: string|null, requires_point: bool}> shipping method code => stored
     *                                                                               service (null when none is assigned); unmapped methods are absent
     */
    public function findPointResolutionsByChannelCode(string $channelCode): array;

    /**
     * Service code, name and `requires_point` of the mapping of a shipping method in a channel as plain
     * scalars, in one query that hydrates no entity (the shipment draft needs nothing else).
     *
     * @return array{code: string, name: string|null, requires_point: bool}|null null when unmapped or no service is assigned
     */
    public function findServiceByChannelAndShippingMethodCodes(string $channelCode, string $shippingMethodCode): ?array;

    /**
     * Ids of mappings whose shipping method is no longer assigned to the mapping's channel (ADR-0008,
     * decision 10). Such mappings are kept for existing orders and flagged in the admin grid; one query
     * for all of them, so the grid does not load the channels of every method.
     *
     * @return list<int>
     */
    public function findDetachedMappingIds(): array;

    /**
     * Distinct (service code, service name) pairs of ALL mappings, read without hydrating entities. The admin grid
     * builds its service labels from it, so a code is shown next to the name only when the same name stands for
     * more than one code across the whole list, not just on the current page or filter.
     *
     * @return list<array{code: string, name: string|null}>
     */
    public function findDistinctServices(): array;

    /**
     * Service codes of all shipping method mappings of one channel whose shipping defaults turn carrier logos on,
     * keyed by shipping method code, read in one query without hydrating entities. The shop checkout picks a
     * carrier logo for every offered method from it (ADR-0020), so the shipping step costs one query per channel
     * instead of one per method, whether the logos are on or off.
     *
     * @param string $channelCode code of the order's channel
     *
     * @return array<string, string> shipping method code => Polkurier service code; methods without a mapping are
     *                               absent, and the result is empty when the channel has no shipping defaults or
     *                               they leave carrier logos off
     */
    public function findCarrierLogoServiceCodesByChannelCode(string $channelCode): array;
}
