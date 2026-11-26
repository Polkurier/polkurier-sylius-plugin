<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;

/**
 * Resets a shipment draft to the values computed from the order (ADR-0011 D3, P6).
 *
 * A thin use case that keeps the admin adapter talking to the application layer instead of the
 * store port directly. Collaborates with ShipmentDraftStore.
 *
 * @internal
 */
final class DiscardShipmentDraft
{
    public function __construct(private readonly ShipmentDraftStore $store)
    {
    }

    /**
     * @param int $shipmentId      Sylius shipment id
     * @param int $expectedVersion version the admin saw
     *
     * @throws DraftConflictException when the stored version differs or there is no stored draft
     */
    public function __invoke(int $shipmentId, int $expectedVersion): void
    {
        $this->store->discard($shipmentId, $expectedVersion);
    }
}
