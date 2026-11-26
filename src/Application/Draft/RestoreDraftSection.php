<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;

/**
 * Puts one section of a stored shipment draft back on the values computed from the order and the
 * channel (ADR-0014 D10, W2b "Restore"), keeping every other change.
 *
 * Use case behind the per-card "Restore" button of the draft page; the whole-draft reset stays with
 * DiscardShipmentDraft. Works on the stored draft only: unsaved edits on the page are not part of it.
 * When the restored section was the last override, the stored draft is discarded instead of saving an
 * empty one, so the draft is no longer marked as edited. Collaborates with ShipmentDraftStore, whose
 * optimistic version check turns a concurrent change into DraftConflictException.
 *
 * @internal
 */
final class RestoreDraftSection
{
    public function __construct(private readonly ShipmentDraftStore $store)
    {
    }

    /**
     * @param int          $shipmentId      Sylius shipment id
     * @param DraftSection $section         section to restore
     * @param int          $expectedVersion version of the stored draft the admin saw
     *
     * @return bool true when the section held a change and was restored; false when there was nothing
     *              to restore (nothing is written then)
     *
     * @throws DraftConflictException when there is no stored draft or its version differs
     */
    public function __invoke(int $shipmentId, DraftSection $section, int $expectedVersion): bool
    {
        $stored = $this->store->find($shipmentId);
        if (null === $stored || $stored->version !== $expectedVersion) {
            throw new DraftConflictException('The stored draft changed.');
        }
        if (!$stored->overrides->changes($section)) {
            return false;
        }

        $remaining = $stored->overrides->without($section);
        if ($remaining->isEmpty()) {
            $this->store->discard($shipmentId, $expectedVersion);
        } else {
            $this->store->save($shipmentId, $remaining, $expectedVersion);
        }

        return true;
    }
}
