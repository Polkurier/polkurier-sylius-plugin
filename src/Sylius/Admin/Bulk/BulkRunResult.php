<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Bulk\BulkRowOutcome;

/**
 * The last bulk run as the result panel of the bulk page shows it after the redirect (ADR-0028 K4, K12): one row per
 * ticked shipment, the stop reason, the shipments not started and the run's correlation id.
 *
 * Kept in the session by BulkResultsMemory under a random token; holds codes and ids only (see BulkRunResultRow).
 *
 * @internal
 */
final readonly class BulkRunResult
{
    /**
     * @param string                 $correlationId run correlation id (ties the run's log entries together)
     * @param string|null            $stop          BulkStop value, null when every row got its turn
     * @param list<BulkRunResultRow> $rows          rows in run order
     */
    public function __construct(
        public string $correlationId,
        public ?string $stop,
        public array $rows,
    ) {
    }

    /**
     * Shipments the run did not start, which "send the rest" offers again (K4).
     *
     * @return list<int>
     */
    public function notStartedShipmentIds(): array
    {
        return array_values(array_map(
            static fn (BulkRunResultRow $row): int => $row->shipmentId,
            array_filter($this->rows, static fn (BulkRunResultRow $row): bool => BulkRowOutcome::NotStarted->value === $row->outcome),
        ));
    }

    /**
     * Rows per outcome value, every BulkRowOutcome present.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = array_fill_keys(array_map(static fn (BulkRowOutcome $outcome): string => $outcome->value, BulkRowOutcome::cases()), 0);
        foreach ($this->rows as $row) {
            $counts[$row->outcome] = ($counts[$row->outcome] ?? 0) + 1;
        }

        return $counts;
    }
}
