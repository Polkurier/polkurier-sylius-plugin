<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Sylius\Component\Core\Model\ShipmentInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Gate in front of the shipment draft for the compact block of the admin order page (ADR-0011, decision 8).
 *
 * The draft is computed only for a ready shipment of a new order; a shipment already marked as shipped
 * (ADR-0014 D12) gets just a link to prepare the order, without computing the draft, so that the order page of a
 * shop with many old shipments stays cheap. Every other shipment is answered before any query runs. The draft itself comes from ShipmentDraftProvider, which memoizes
 * it per request, so the block and the draft page never compute it twice. Reads only, never the API.
 *
 * @internal
 */
final class ShipmentDraftRuntime implements RuntimeExtensionInterface
{
    public function __construct(private readonly ShipmentDraftProvider $drafts)
    {
    }

    /**
     * The draft of a shipment, for the shipment row of the admin order page.
     *
     * @param mixed $shipment shipment rendered by the page; anything but a persisted Core shipment yields null
     *
     * @return ShipmentDraft|null null when the shipment is not ready, its order is not new, it has no id,
     *                            or it cannot be turned into a draft (no channel)
     */
    public function draftOf(mixed $shipment): ?ShipmentDraft
    {
        if (!$shipment instanceof ShipmentInterface || !is_int($shipment->getId())) {
            return null;
        }
        if (DraftEligibility::Open !== ShipmentDraftPageRenderer::eligibility($shipment)) {
            return null;
        }

        try {
            return $this->drafts->forShipment($shipment);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether the order page offers a plain "prepare the Polkurier order" link for the shipment (ADR-0014 D12):
     * the shipment is already marked as shipped in Sylius, yet its states still allow an order. Computes no draft.
     *
     * @param mixed $shipment shipment rendered by the page; anything but a persisted Core shipment yields false
     */
    public function canPrepare(mixed $shipment): bool
    {
        return $shipment instanceof ShipmentInterface &&
            is_int($shipment->getId()) &&
            ShipmentDraftPageRenderer::eligibility($shipment)->isWarned();
    }
}
