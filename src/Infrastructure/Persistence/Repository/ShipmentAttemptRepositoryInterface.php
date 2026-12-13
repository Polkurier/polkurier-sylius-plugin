<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentAttemptInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Read access to the operation log, the Polkurier operations recorded per shipment (ADR-0018 R9).
 *
 * The rows are written by DoctrineShipmentSubmissionStore through DBAL; this repository only reads them for the
 * admin operation log grid. It never writes: the entity is mapped `read-only`.
 *
 * @template T of PolkurierShipmentAttemptInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface ShipmentAttemptRepositoryInterface extends RepositoryInterface
{
    /** Alias of the Sylius shipment in the list query. */
    public const ALIAS_SHIPMENT = 'shipment';

    /** Alias of the Sylius order (`order` is a DQL keyword). */
    public const ALIAS_ORDER = 'syliusOrder';

    /** Alias of the order's channel; the grid filters by channel on `channel.id`. */
    public const ALIAS_CHANNEL = 'channel';

    /** Alias of the admin who triggered the attempt (left join: null for cron runs and deleted admins). */
    public const ALIAS_ADMIN_USER = 'adminUser';

    /**
     * Query of the operation log grid: attempts with their shipment, order, channel and admin fetched in the
     * same query, so rendering the order number, channel or admin of a row costs no query per row.
     *
     * Only to-one associations are joined, so a COUNT of root ids needs no DISTINCT and unused joins can be
     * dropped without changing the result. The grid reads it through ShipmentAttemptGridDataProvider (audit
     * PERF-11): order and limit are decided by an id query on the attempt table alone (`startedAt` walks the
     * started_at index) and the joins serve only the hydration of that page by id. The channel and order-number
     * filters need the joins, so they keep the single joined page query: the two-step form is slower there
     * (measured, ADR-0018). Hydrating Sylius entities adds a constant number of queries per page that do not grow
     * with the rows: the channel's eager locale and currency (one batched query each, none when already loaded)
     * and the admin's avatar (inverse one-to-one, one query per distinct admin on the page). They are not joined
     * on purpose: joining those tiny tables makes MySQL drop the started_at index for a full scan with filesort.
     * Filters and sorting use the aliases of this interface; ordering is left to the grid.
     *
     * @return QueryBuilder root alias `o`
     */
    public function createListQueryBuilder(): QueryBuilder;
}
