<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

/**
 * Outcome of one bulk run (ADR-0028): one row per distinct shipment in input order, the reason the run stopped early
 * (if it did) and the run's correlation id, which ties the run's log entries together.
 *
 * Holds no request or recipient data: each row carries only its CreateShipmentReport and tracking report.
 *
 * @internal
 */
final class BulkCreateReport
{
    /**
     * @param list<BulkCreateRow> $rows          one row per distinct shipment, in input order
     * @param BulkStop|null       $stop          why the run stopped before its last row; null when every row got its turn
     * @param string              $correlationId id of the run in the logs
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?BulkStop $stop,
        public readonly string $correlationId,
    ) {
    }

    /**
     * Number of rows that ended with the given outcome, for the summary of the result page.
     */
    public function countOf(BulkRowOutcome $outcome): int
    {
        return \count(array_filter($this->rows, static fn (BulkCreateRow $row): bool => $outcome === $row->outcome));
    }

    /**
     * Counts of all outcomes, keyed by BulkRowOutcome value; outcomes with no row are 0.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = array_fill_keys(array_map(static fn (BulkRowOutcome $outcome): string => $outcome->value, BulkRowOutcome::cases()), 0);
        foreach ($this->rows as $row) {
            ++$counts[$row->outcome->value];
        }

        return $counts;
    }

    /**
     * Shipments the run did not start, which the "send the rest" button offers again (K4).
     *
     * @return list<int>
     */
    public function notStartedShipmentIds(): array
    {
        $ids = [];
        foreach ($this->rows as $row) {
            if (BulkRowOutcome::NotStarted === $row->outcome) {
                $ids[] = $row->shipmentId;
            }
        }

        return $ids;
    }
}
