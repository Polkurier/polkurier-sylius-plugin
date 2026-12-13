<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Bulk\BulkLiveOrder;

/**
 * Read port behind the Sylius admin bulk shipping page (ADR-0028 W5).
 *
 * Exists so the page learns the Polkurier rows of every selected shipment with a constant number of queries instead of
 * one lookup per shipment. Implementations read the database only, never the API (invariant 1), and select no frozen
 * request, recipient data or price.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface BulkSelectionReader
{
    /**
     * Sylius shipments of the given `polkurier_shipment` rows, for the bulk action of the Zlecenia list (labels mode).
     *
     * Unknown row ids are absent from the result. An empty id list runs no query.
     *
     * @param list<int> $rowIds ids of `polkurier_shipment` rows, at most a few hundred
     *
     * @return array<int, int> row id => Sylius shipment id
     */
    public function shipmentsOfRows(array $rowIds): array;

    /**
     * The live Polkurier rows of the given shipments: the active row when it is past `draft`, and every detached row
     * that is not `cancelled` (ADR-0024). An empty id list runs no query.
     *
     * @param list<int> $shipmentIds Sylius shipment ids, at most a few hundred
     *
     * @return list<BulkLiveOrder> by shipment id, then row id
     */
    public function liveOrdersOf(array $shipmentIds): array;
}
