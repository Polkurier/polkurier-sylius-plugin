<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Submission;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\DetachedOrders;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Per-request memo of the live detached orders of a shipment (ADR-0024), for the Sylius admin adapters.
 *
 * The draft source (ShipmentDraftSourceFactory), and in S3 the order page and the draft page cards, ask for the same
 * shipment several times while rendering one page; this keeps it at one indexed query per shipment and request
 * (ShipmentSubmissionStore::detachedOrdersOf()). Cleared on kernel.reset. Use cases that guard a write (CreateShipment,
 * StartAdditionalOrder) read the store directly inside the shipment lock instead, never this memo.
 *
 * @internal
 */
final class DetachedOrdersProvider implements ResetInterface
{
    /** @var array<int, DetachedOrders> */
    private array $memo = [];

    public function __construct(private readonly ShipmentSubmissionStore $submissions)
    {
    }

    /**
     * The live detached orders of the shipment, read once per request.
     *
     * @param int $shipmentId Sylius shipment id
     *
     * @return DetachedOrders readable orders oldest first and the count including unreadable rows
     */
    public function of(int $shipmentId): DetachedOrders
    {
        return $this->memo[$shipmentId] ??= $this->submissions->detachedOrdersOf($shipmentId);
    }

    public function reset(): void
    {
        $this->memo = [];
    }
}
