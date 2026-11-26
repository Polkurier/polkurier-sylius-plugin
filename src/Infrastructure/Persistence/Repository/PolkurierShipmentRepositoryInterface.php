<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of Polkurier shipments of Sylius shipments (ADR-0011 D3).
 *
 * @template T of PolkurierShipmentInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface PolkurierShipmentRepositoryInterface extends RepositoryInterface
{
    /** Alias of the Sylius shipment in the list query. */
    public const ALIAS_SHIPMENT = 'shipment';

    /** Alias of the Sylius order (`order` is a DQL keyword). */
    public const ALIAS_ORDER = 'syliusOrder';

    /** Alias of the order's channel; the grid filters by channel on `channel.id`. */
    public const ALIAS_CHANNEL = 'channel';

    /**
     * The active row of the Sylius shipment, one query without joins; null when there is none.
     *
     * @return T|null
     */
    public function findActiveByShipmentId(int $shipmentId): ?PolkurierShipmentInterface;

    /**
     * Query of the read-only Zlecenia list (R9 S9, ADR-0018 D2): the rows with their Sylius shipment, order and
     * channel fetched in the same query, so the order number and channel of a row cost no query per row.
     *
     * Only to-one associations are joined (no fetch-join collection, no output walkers: one COUNT and one page
     * query), and the Polkurier row is selected as a partial object holding the closed list of listed columns, so
     * the frozen `request_snapshot`, the recipient override and the other JSON blobs are never read from the
     * database. The channel's locale and currency are not joined on purpose (see ShipmentAttemptRepositoryInterface).
     * Ordering is left to the grid (`id`, the primary key: newest rows first without a filesort).
     *
     * @return QueryBuilder root alias `o`
     */
    public function createListQueryBuilder(): QueryBuilder;
}
