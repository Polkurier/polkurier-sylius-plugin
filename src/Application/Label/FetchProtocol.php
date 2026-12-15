<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin "download the protocol" action (R7b, ADR-0033).
 *
 * A thin facade over the shared ShipmentDocumentFetch engine: it fixes the document kind and the ProtocolProvider port,
 * and keeps the constructor and the invocation that the admin action and the container wire. All rules (lock, guards,
 * recorded profile, audit row, logs) live in the engine.
 *
 * @internal
 */
final class FetchProtocol
{
    private readonly ShipmentDocumentFetch $engine;

    /**
     * @param bool $simulated whether the transport is `mock`; an order created by another transport is not fetched
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        ProtocolProvider $protocols,
        ShipmentSubmissionStore $submissions,
        ShipmentLabelStore $audit,
        LockFactory $lockFactory,
        ClockInterface $clock,
        LoggerInterface $logger,
        bool $simulated,
    ) {
        $this->engine = new ShipmentDocumentFetch(
            $profileProvider,
            ShipmentDocumentKind::Protocol,
            $protocols->fetch(...),
            $submissions,
            $audit,
            $lockFactory,
            $clock,
            $logger,
            $simulated,
        );
    }

    /**
     * Fetches the handover protocol of the shipment's created order and records the call.
     *
     * Never throws for API, transport or configuration failures: they are reported (and, after a call, recorded).
     * An id that matches no live order of the shipment is Refused (NotCreated); an order without a waybill is Refused (NoWaybill); an order that vanished before the call was recorded is Refused (Conflict). Only another failure of the audit
     * write propagates, after a critical log line, and the file is not handed out.
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $channelCode           channel of the order, whose profile for the recorded environment is used
     * @param string   $postedExternalOrderId external_order_id of the order whose protocol is wanted (the admin saw it on the page)
     * @param int|null $adminUserId           Sylius admin who asked for it, recorded with the call
     *
     * @return LabelFetchReport outcome, the PDF for Fetched, sanitized failure and the order number
     */
    public function __invoke(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId): LabelFetchReport
    {
        return ($this->engine)($shipmentId, $channelCode, $postedExternalOrderId, $adminUserId);
    }
}
