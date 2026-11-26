<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Shipping defaults per channel (ADR-0011 D5, D12, P9).
 *
 * @template T of ChannelShippingDefaultsInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface ChannelShippingDefaultsRepositoryInterface extends RepositoryInterface
{
    /**
     * Stored defaults of the channel with this code as raw column values, in one query that hydrates no
     * entity (the shipment draft maps and tolerates unknown values itself).
     *
     * @return array{weight_unit: string, description_template: string, insurance_mode: string, insurance_amount_minor: int|null, cover_address_id: int|null, default_services: string|null, cod_settlement: string|null, cod_return: string|null}|null
     *                                                                                                                                 null when the channel has no stored defaults
     */
    public function findValuesByChannelCode(string $channelCode): ?array;

    /** Grid query: defaults with their channel joined (no N+1 in the list). */
    public function createListQueryBuilder(): QueryBuilder;
}
