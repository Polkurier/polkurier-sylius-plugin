<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Pagerfanta;
use Sylius\Bundle\GridBundle\Doctrine\ORM\DataSource;
use Sylius\Component\Grid\Data\DataProviderInterface;
use Sylius\Component\Grid\Data\DataSourceProviderInterface;
use Sylius\Component\Grid\Definition\Grid;
use Sylius\Component\Grid\Filtering\FiltersApplicatorInterface;
use Sylius\Component\Grid\Parameters;
use Sylius\Component\Grid\Sorting\SorterInterface;

/**
 * Data provider of the admin operation log grid (ShipmentAttemptGrid, ADR-0018, audit PERF-11): the same rows,
 * filters, sorting and pagination as the default Sylius Grid provider, with queries that stay fast on a large
 * `polkurier_shipment_attempt` table.
 *
 * The grid selects it with GridBuilder::setProvider(); Sylius locates it by service id among the services tagged
 * `sylius.grid_data_provider`. It obtains the ORM data source from the Sylius data source provider (repository
 * method ShipmentAttemptRepositoryInterface::createListQueryBuilder()) and lets the Sylius filters applicator and
 * sorter build the query exactly as for any other grid. It then changes only how that query is executed:
 *
 * - COUNT counts the root id without DISTINCT (the list joins to-one associations only) and keeps only the joins
 *   the WHERE clause needs; the default Doctrine paginator counts DISTINCT ids over all four joins.
 * - When the filters need no join, a page is read in two steps: the ids of the page from the attempt table alone
 *   (newest first walks the started_at index), then the joined rows of exactly those ids, re-ordered by the id
 *   query. A full join with ORDER BY makes MySQL hash-join the channel table and sort the whole attempt table.
 * - When a filter needs a join (channel, order number), the page stays one joined query with LIMIT: the id query
 *   on the joined filter is slower there than the joined query (measured, ADR-0018).
 *
 * The id of the root entity is appended to the sorting in the same direction, so rows with the same started_at
 * keep a stable order across pages.
 *
 * @internal
 */
final class ShipmentAttemptGridDataProvider implements DataProviderInterface
{
    private const IDS_PARAMETER = 'polkurier_page_ids';

    public function __construct(
        private readonly DataSourceProviderInterface $dataSourceProvider,
        private readonly FiltersApplicatorInterface $filtersApplicator,
        private readonly SorterInterface $sorter,
    ) {
    }

    /**
     * Builds the grid's paginator: filters and sorting come from the grid definition and the request parameters,
     * page size is set later by the caller (resource controller) as for the default provider.
     *
     * @return Pagerfanta<object> lazy paginator; out-of-range pages are normalised to the last page
     *
     * @throws \LogicException when the grid is not backed by the Doctrine ORM driver
     */
    public function getData(Grid $grid, Parameters $parameters): Pagerfanta
    {
        $dataSource = $this->dataSourceProvider->getDataSource($grid, $parameters);
        if (!$dataSource instanceof DataSource) {
            throw new \LogicException(sprintf('Grid "%s" needs the Doctrine ORM driver, got data source "%s".', $grid->getCode(), get_debug_type($dataSource)));
        }

        $this->filtersApplicator->apply($dataSource, $grid, $parameters);
        $this->sorter->sort($dataSource, $grid, $parameters);

        $queryBuilder = $dataSource->getQueryBuilder();
        $rootAlias = $queryBuilder->getRootAliases()[0];
        $idField = $rootAlias . '.' . $queryBuilder->getEntityManager()
            ->getClassMetadata($queryBuilder->getRootEntities()[0])
            ->getSingleIdentifierFieldName();
        self::addIdTieBreaker($queryBuilder, $idField);

        $countQueryBuilder = self::withoutUnusedLeftJoins($queryBuilder, ['where'])
            ->select(sprintf('COUNT(%s)', $idField))
            ->distinct(false)
            ->resetDQLPart('orderBy');
        self::removeUnusedParameters($countQueryBuilder);

        $idQueryBuilder = self::withoutUnusedLeftJoins($queryBuilder, ['where', 'orderBy'])
            ->select($idField)
            ->distinct(false);
        self::removeUnusedParameters($idQueryBuilder);

        $slice = [] === $idQueryBuilder->getDQLPart('join')
            ? static fn (int $offset, int $length): array => self::pageByIds($queryBuilder, $idQueryBuilder, $rootAlias, $idField, $offset, $length)
            : static fn (int $offset, int $length): array => self::joinedPage($queryBuilder, $offset, $length);

        /** @var Pagerfanta<object> $paginator */
        $paginator = new Pagerfanta(new CallbackAdapter(
            static fn (): int => max(0, (int) $countQueryBuilder->getQuery()->getSingleScalarResult()),
            $slice,
        ));
        /** @var int|string $page */
        $page = $parameters->get('page', 1);
        $page = (int) $page;
        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setCurrentPage($page > 0 ? $page : 1);

        return $paginator;
    }

    /**
     * Appends the root id in the direction of the last sort expression (newest first when there is none).
     */
    private static function addIdTieBreaker(QueryBuilder $queryBuilder, string $idField): void
    {
        $direction = 'DESC';
        /** @var list<OrderBy> $orderBy */
        $orderBy = $queryBuilder->getDQLPart('orderBy');
        foreach ($orderBy as $expression) {
            foreach ($expression->getParts() as $part) {
                [$field, $partDirection] = array_pad(preg_split('/\s+/', trim($part)) ?: [], 2, 'ASC');
                if ($field === $idField) {
                    return;
                }
                $direction = 'DESC' === strtoupper($partDirection) ? 'DESC' : 'ASC';
            }
        }

        $queryBuilder->addOrderBy($idField, $direction);
    }

    /**
     * A copy of the query without the LEFT JOINs that the given DQL parts do not reference, directly or through an
     * alias joined via them. LEFT JOINs of to-one associations never change the number of root rows, so dropping
     * them keeps the result; INNER JOINs filter rows and always stay.
     *
     * @param list<string> $usedIn DQL parts whose alias references keep a join (e.g. where, orderBy)
     */
    private static function withoutUnusedLeftJoins(QueryBuilder $queryBuilder, array $usedIn): QueryBuilder
    {
        $copy = clone $queryBuilder;
        /** @var array<string, list<Join>> $joinsByRoot */
        $joinsByRoot = $copy->getDQLPart('join');

        $references = '';
        foreach ($usedIn as $part) {
            $value = $copy->getDQLPart($part);
            foreach (\is_array($value) ? $value : [$value] as $expression) {
                $references .= ' ' . $expression;
            }
        }

        $kept = [];
        do {
            $changed = false;
            foreach ($joinsByRoot as $joins) {
                foreach ($joins as $join) {
                    $alias = (string) $join->getAlias();
                    if (isset($kept[$alias]) || (Join::LEFT_JOIN === $join->getJoinType() && !self::referencesAlias($references, $alias))) {
                        continue;
                    }
                    // The join stays; whatever it is joined through or conditioned on must stay as well.
                    $kept[$alias] = true;
                    $references .= ' ' . $join->getJoin() . ' ' . $join->getCondition();
                    $changed = true;
                }
            }
        } while ($changed);

        $copy->resetDQLPart('join');
        foreach ($joinsByRoot as $joins) {
            foreach ($joins as $join) {
                $alias = (string) $join->getAlias();
                if (!isset($kept[$alias])) {
                    continue;
                }
                $condition = $join->getCondition();
                $arguments = [$join->getJoin(), $alias, $join->getConditionType(), null === $condition ? null : (string) $condition, $join->getIndexBy()];
                if (Join::LEFT_JOIN === $join->getJoinType()) {
                    $copy->leftJoin(...$arguments);
                } else {
                    $copy->innerJoin(...$arguments);
                }
            }
        }

        return $copy;
    }

    /**
     * Whether the DQL fragment references the alias as an identifier (`alias.field` or a bare `alias`), not as part
     * of a parameter (`:channel_id`), a path (`o.channel`) or a longer name.
     */
    private static function referencesAlias(string $dql, string $alias): bool
    {
        return 1 === preg_match('/(?<![\w:.?$])' . preg_quote($alias, '/') . '(?!\w)/', $dql);
    }

    /**
     * Drops bound parameters that the query no longer references (e.g. from a pruned join condition), which Doctrine
     * would otherwise reject.
     */
    private static function removeUnusedParameters(QueryBuilder $queryBuilder): void
    {
        $dql = $queryBuilder->getDQL();
        $queryBuilder->setParameters($queryBuilder->getParameters()->filter(
            static fn (Parameter $parameter): bool => 1 === preg_match(
                '/[:?]' . preg_quote($parameter->getName(), '/') . '(?!\w)/',
                $dql,
            ),
        ));
    }

    /**
     * Two-step page: ids by the filtered and sorted id query, then the joined rows of those ids in the same order.
     *
     * @return list<object>
     */
    private static function pageByIds(QueryBuilder $queryBuilder, QueryBuilder $idQueryBuilder, string $rootAlias, string $idField, int $offset, int $length): array
    {
        $ids = (clone $idQueryBuilder)
            ->setFirstResult($offset)
            ->setMaxResults($length)
            ->getQuery()
            ->getSingleColumnResult();
        if ([] === $ids) {
            return [];
        }

        // The filters were applied by the id query: the page query only fetches the rows (and their joins) by id.
        $pageQueryBuilder = (clone $queryBuilder)
            ->resetDQLPart('where')
            ->resetDQLPart('orderBy')
            ->andWhere(sprintf('%s IN (:%s)', $idField, self::IDS_PARAMETER))
            ->indexBy($rootAlias, $idField);
        self::removeUnusedParameters($pageQueryBuilder);
        $pageQueryBuilder->setParameter(self::IDS_PARAMETER, $ids);

        /** @var array<int|string, object> $rows */
        $rows = $pageQueryBuilder->getQuery()->getResult();

        $page = [];
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $page[] = $rows[$id];
            }
        }

        return $page;
    }

    /**
     * Single-query page: the filtered, sorted and joined query with LIMIT (only to-one joins, so rows equal roots).
     *
     * @return list<object>
     */
    private static function joinedPage(QueryBuilder $queryBuilder, int $offset, int $length): array
    {
        /** @var list<object> $rows */
        $rows = (clone $queryBuilder)
            ->setFirstResult($offset)
            ->setMaxResults($length)
            ->getQuery()
            ->getResult();

        return $rows;
    }
}
