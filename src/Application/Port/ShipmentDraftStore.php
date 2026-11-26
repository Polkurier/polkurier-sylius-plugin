<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Draft\DraftConflictException;
use Polkurier\SyliusPlugin\Application\Draft\DraftOverrides;
use Polkurier\SyliusPlugin\Application\Draft\StoredDraft;

/**
 * Persistence of the admin's draft edits, one active draft per Sylius shipment (ADR-0011 D3, P6),
 * implemented by Doctrine over the `polkurier_shipment` table.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentDraftStore
{
    /** The stored draft of the shipment, one query; null when the admin never saved one. */
    public function find(int $shipmentId): ?StoredDraft;

    /**
     * Creates or replaces the stored overrides of the shipment's draft.
     *
     * @param int|null $expectedVersion version the admin edited; null when no draft was stored yet
     *
     * @return int the new version
     *
     * @throws DraftConflictException when the stored version differs, a draft appeared meanwhile, or the shipment does not exist
     */
    public function save(int $shipmentId, DraftOverrides $overrides, ?int $expectedVersion): int;

    /**
     * Removes the stored draft so the draft is computed from the order again ("reset").
     *
     * @throws DraftConflictException when the stored version differs or there is no stored draft
     */
    public function discard(int $shipmentId, int $expectedVersion): void;
}
