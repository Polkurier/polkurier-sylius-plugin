<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the bulk "combined handover protocol" action (R7b-P2, ADR-0033 P13-P18): one protocol PDF for
 * several created Polkurier orders of one account, fetched with one `get_protocol` call; the list a courier signs.
 *
 * Lives in the Application layer between the bulk admin POST action and the ProtocolBundleProvider port. The work is
 * done by ShipmentDocumentBundleFetch, shared with the combined label: the same all-or-nothing eligibility (live
 * `created`, order number, at least one waybill, no Polkurier status `A`), one account, the protocol lock of every
 * shipment, one `get_protocol` audit row per order with the shared correlation id. Unlike the combined label the
 * request is not split by `bulk.label_group_size`: the service groups the orders by carrier and sender itself, and
 * a split would tear those lists apart (measured on the test API: 150 numbers in 1.6 s, 1.3 MB). The upper bound is
 * `bulk.max_shipments`.
 *
 * @internal
 */
final class FetchProtocolBundle
{
    private readonly ShipmentDocumentBundleFetch $engine;

    /**
     * @param bool $simulated    whether the transport is `mock`; an order created by another transport is not fetched
     * @param int  $maxShipments `bulk.max_shipments`: orders one combined protocol carries at most
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        ProtocolBundleProvider $protocols,
        ShipmentSubmissionStore $submissions,
        ShipmentLabelStore $audit,
        LockFactory $lockFactory,
        ClockInterface $clock,
        LoggerInterface $logger,
        bool $simulated,
        int $maxShipments,
    ) {
        $this->engine = new ShipmentDocumentBundleFetch(
            $profileProvider,
            ShipmentDocumentKind::Protocol,
            $protocols->fetchMany(...),
            $submissions,
            $audit,
            $lockFactory,
            $clock,
            $logger,
            $simulated,
            min($maxShipments, ProtocolBundleProvider::MAX_TARGETS),
        );
    }

    /**
     * Fetches the combined handover protocol of the selected orders and records the call for each of them.
     *
     * Never throws for API, transport or configuration failures: they are reported (and, after the call, recorded).
     * Only a failure of an audit write other than a conflict propagates, after the remaining rows were attempted and
     * a critical log line, and the file is not handed out.
     *
     * @param list<LabelBundleItem> $items       the orders selected on the page, each with its shipment and channel
     * @param int|null              $adminUserId Sylius admin who asked for the protocol, recorded with every row
     *
     * @return FetchLabelBundleReport outcome (kind Protocol), the PDF for Fetched, expected counts and the shipments at fault
     */
    public function __invoke(array $items, ?int $adminUserId): FetchLabelBundleReport
    {
        return ($this->engine)($items, $adminUserId);
    }
}
