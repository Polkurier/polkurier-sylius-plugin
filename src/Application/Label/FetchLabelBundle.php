<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the bulk "combined labels" action (ADR-0028 K14-K16, invariants 5 and 6): one merged PDF for several
 * created Polkurier orders of one account, fetched with one `get_label` call.
 *
 * Lives in the Application layer between the bulk admin POST action and the LabelBundleProvider port, and applies the
 * guards of FetchLabel to every selected order. The work is done by ShipmentDocumentBundleFetch, shared with the
 * combined handover protocol (R7b-P2, ADR-0033); this class only fixes the kind, the port and the group limit.
 * Order of work: the selection limit (`bulk.max_shipments`, `bulk.label_group_size`) and duplicates; FetchLabel's non-blocking label lock of every shipment involved (any busy shipment refuses the bundle);
 * every order read through ShipmentSubmissionStore::lookupOrder() (live `created` with an order number, at least one
 * waybill and no Polkurier status `A`; detached orders count, K15); the profile of each order's create attempt
 * (RecordedProfileGuard with the order's channel); one account for all of them; one call; one `get_label` audit row
 * per order with the shared correlation id (K16: `fetched` means "asked for in the bundle"); the report.
 *
 * The plugin never drops an order silently: one failing order refuses the whole bundle and the report names the
 * shipments at fault. The service may still skip a number on its side, so the report carries the expected order
 * and parcel counts. Nothing is retried. The file is never stored; when any audit row cannot be written it is not
 * handed out. Logs (channel `polkurier`) carry ids, counts, sizes and categories; never the file, descriptions,
 * API texts or credentials.
 *
 * @internal
 */
final class FetchLabelBundle
{
    private readonly ShipmentDocumentBundleFetch $engine;

    /**
     * @param bool $simulated    whether the transport is `mock`; an order created by another transport is not fetched
     * @param int  $maxShipments `bulk.max_shipments`: upper bound of the group size
     * @param int  $groupSize    `bulk.label_group_size`: orders one combined label carries at most (capped by `$maxShipments`)
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        LabelBundleProvider $labels,
        ShipmentSubmissionStore $submissions,
        ShipmentLabelStore $audit,
        LockFactory $lockFactory,
        ClockInterface $clock,
        LoggerInterface $logger,
        bool $simulated,
        int $maxShipments,
        int $groupSize,
    ) {
        $this->engine = new ShipmentDocumentBundleFetch(
            $profileProvider,
            ShipmentDocumentKind::Label,
            $labels->fetchMany(...),
            $submissions,
            $audit,
            $lockFactory,
            $clock,
            $logger,
            $simulated,
            min($maxShipments, $groupSize, LabelBundleProvider::MAX_TARGETS),
        );
    }

    /**
     * Fetches the merged label of the selected orders and records the call for each of them.
     *
     * Never throws for API, transport or configuration failures: they are reported (and, after the call, recorded).
     * Only a failure of an audit write other than a conflict propagates, after the remaining rows were attempted and
     * a critical log line, and the file is not handed out.
     *
     * @param list<LabelBundleItem> $items       the orders selected on the page, each with its shipment and channel
     * @param int|null              $adminUserId Sylius admin who asked for the labels, recorded with every row
     *
     * @return FetchLabelBundleReport outcome, the merged PDF for Fetched, expected counts and the shipments at fault
     */
    public function __invoke(array $items, ?int $adminUserId): FetchLabelBundleReport
    {
        return ($this->engine)($items, $adminUserId);
    }
}
