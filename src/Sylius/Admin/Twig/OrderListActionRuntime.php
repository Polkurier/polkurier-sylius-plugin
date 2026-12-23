<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\OrderList\OrderListTarget;
use Polkurier\SyliusPlugin\Application\Port\OrderShipmentStatesReader;
use Psr\Clock\ClockInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Data of the quick action in the rows of the Sylius admin order list (ADR-0026): the Polkurier shipments of a row's
 * order worth opening, with the effective state (ADR-0038 K5).
 *
 * The first row of a page reads the states of every order of the page with ONE call of OrderShipmentStatesReader and
 * memoises them, so the other rows cost nothing (invariant 2). Never touches the ORM relations of the order (no lazy
 * loading of shipments) and never the API; a missing or foreign page degrades to reading just the requested order.
 *
 * @internal
 */
final class OrderListActionRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** Upper bound of the orders read in one call; a grid page is at most 50 rows, the cap only guards odd input. */
    private const PAGE_CAP = 200;

    /** @var array<int, list<OrderListTarget>> Sylius order id => its targets (empty list: nothing to show) */
    private array $memo = [];

    public function __construct(
        private readonly OrderShipmentStatesReader $reader,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The targets of the quick action for one order row.
     *
     * @param mixed $order    the row of the grid; anything but a persisted Sylius order gives no targets
     * @param mixed $pageRows the rows of the current grid page (`grid.data`), used only to batch the read; copied, never
     *                        iterated, so the table's own walk over the pager is not disturbed
     *
     * @return list<OrderListTarget> empty when the row shows no action
     */
    public function targets(mixed $order, mixed $pageRows): array
    {
        if (!$order instanceof OrderInterface || !\is_int($order->getId())) {
            return [];
        }
        $id = $order->getId();

        if (!isset($this->memo[$id])) {
            $this->load($id, $pageRows);
        }

        return $this->memo[$id] ?? [];
    }

    /** Drops the memo, so a long-running worker does not serve the states of an earlier request. */
    public function reset(): void
    {
        $this->memo = [];
    }

    private function load(int $requested, mixed $pageRows): void
    {
        $ids = [$requested => $requested];
        foreach (self::rowsOf($pageRows) as $row) {
            if (\count($ids) >= self::PAGE_CAP) {
                break;
            }
            if ($row instanceof OrderInterface && \is_int($row->getId())) {
                $ids[$row->getId()] = $row->getId();
            }
        }

        $states = $this->reader->forOrders(array_values($ids));
        $now = $this->clock->now();
        foreach ($ids as $id) {
            $targets = [];
            foreach ($states[$id] ?? [] as $state) {
                $target = OrderListTarget::of($state, $now);
                if (null !== $target) {
                    $targets[] = $target;
                }
            }
            $this->memo[$id] = $targets;
        }
    }

    /**
     * The rows of the grid page as a plain array, without moving any iterator the table is looping over.
     *
     * `grid.data` is a Pagerfanta whose iterator is the very iterator of its cached page results, the one the order
     * table walks while it renders this action: iterating it here would end the table after the first row. So only
     * values that can be copied are read (an array, an ArrayIterator, the array or ArrayIterator page results of a
     * pager); anything else yields no rows and the runtime reads the requested order alone.
     *
     * @return array<array-key, mixed>
     */
    private static function rowsOf(mixed $pageRows): array
    {
        if (\is_object($pageRows) && !$pageRows instanceof \ArrayIterator && method_exists($pageRows, 'getCurrentPageResults')) {
            $pageRows = $pageRows->getCurrentPageResults();
        }

        return match (true) {
            \is_array($pageRows) => $pageRows,
            $pageRows instanceof \ArrayIterator => $pageRows->getArrayCopy(),
            default => [],
        };
    }
}
