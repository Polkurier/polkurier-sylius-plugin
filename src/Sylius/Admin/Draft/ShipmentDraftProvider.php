<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Draft;

use Polkurier\SyliusPlugin\Application\Draft\DraftFormBasis;
use Polkurier\SyliusPlugin\Application\Draft\DraftSection;
use Polkurier\SyliusPlugin\Application\Draft\InheritedDraftValues;
use Polkurier\SyliusPlugin\Application\Draft\PrepareShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\RecipientFingerprint;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Draft\StoredDraft;
use Polkurier\SyliusPlugin\Application\Port\ShipmentDraftStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\Model\ShipmentDraftFormData;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Per-request memo of shipment drafts for the admin views (Sylius adapter layer).
 *
 * Several hooks of one admin page ask for the draft of the same shipment; the draft is computed once
 * (ShipmentDraftSourceFactory + the stored edits from ShipmentDraftStore + PrepareShipmentDraft) and reused. kernel.reset clears the memo between
 * requests of a long-running worker, so a draft never outlives its request.
 *
 * inheritedFor() gives the values the always editable sections inherit (ADR-0014 W2b-2), which the save compares
 * the submitted form with. formBasisFor() gives the basis of the values the draft form is prefilled with (G1), which the
 * page embeds and the save compares with the basis computed when the form is posted.
 *
 * @internal
 */
final class ShipmentDraftProvider implements ResetInterface
{
    /** @var array<int, ShipmentDraft> */
    private array $drafts = [];

    /** @var array<int, string> RecipientFingerprint of the order recipient data each memoized draft was built from */
    private array $fingerprints = [];

    public function __construct(
        private readonly ShipmentDraftSourceFactory $sources,
        private readonly PrepareShipmentDraft $prepare,
        private readonly ShipmentDraftStore $store,
    ) {
    }

    /**
     * @param ShipmentInterface $shipment shipment rendered by the page
     *
     * @throws \InvalidArgumentException when the shipment cannot be turned into a draft source
     */
    public function forShipment(ShipmentInterface $shipment): ShipmentDraft
    {
        $id = $shipment->getId();
        if (is_int($id) && isset($this->drafts[$id])) {
            return $this->drafts[$id];
        }

        $source = $this->sources->fromShipment($shipment);
        $draft = $this->prepare->prepare($source, $this->store->find($source->shipmentId));
        $this->fingerprints[$draft->shipmentId] = RecipientFingerprint::of($source);

        return $this->drafts[$draft->shipmentId] = $draft;
    }

    /**
     * Basis of the values the shipment's draft form is prefilled with now (ADR-0014 D10, G1): rendered into the form
     * on GET and recomputed on POST, so a change of the order or the channel in between is detected instead of
     * turning untouched fields into overrides. Reuses the memoized draft and its recipient fingerprint; calls no API.
     *
     * @param ShipmentInterface $shipment shipment whose draft form is rendered or saved
     *
     * @throws \InvalidArgumentException when the shipment cannot be turned into a draft source
     */
    public function formBasisFor(ShipmentInterface $shipment): DraftFormBasis
    {
        $draft = $this->forShipment($shipment);
        $fingerprint = $this->fingerprints[$draft->shipmentId] ?? RecipientFingerprint::of($this->sources->fromShipment($shipment));

        return DraftFormBasis::of(ShipmentDraftFormData::fromDraft($draft)->toDraftEdit(), $fingerprint);
    }

    /**
     * Values the parcel, description, insurance, additional services, recipient and cash on delivery of the
     * shipment's draft inherit from the order and the channel: the values each of these sections shows after
     * "Restore" (ADR-0014 W2b-2, W2b-3, W3). The inherited recipient is the draft's order recipient (order values with
     * the parser split of the order street), and the inherited cash on delivery follows the payment method mapping of the channel.
     *
     * Reuses the memoized draft when the stored draft overrides none of InheritedDraftValues::SECTIONS (the common
     * case, no extra query; a stored recipient override alone needs none either, ADR-0014 W3); otherwise, also for a
     * stored cash on delivery override, computes the draft once more from the stored overrides without them, keeping
     * the recipient override, the pickup, the recipient point, the version and the overrides of the other sections.
     * Calls no API.
     *
     * @param ShipmentInterface $shipment shipment whose draft form is being saved
     *
     * @throws \InvalidArgumentException when the shipment cannot be turned into a draft source
     */
    public function inheritedFor(ShipmentInterface $shipment): InheritedDraftValues
    {
        $draft = $this->forShipment($shipment);
        $stored = $draft->stored;
        $overridden = null !== $stored && [] !== array_filter(
            InheritedDraftValues::SECTIONS,
            static fn (DraftSection $section): bool => $stored->overrides->changes($section),
        );
        if (!$overridden) {
            return InheritedDraftValues::of($draft);
        }

        $remaining = $stored->overrides;
        foreach (InheritedDraftValues::SECTIONS as $section) {
            $remaining = $remaining->without($section);
        }

        return InheritedDraftValues::of($this->prepare->prepare(
            $this->sources->fromShipment($shipment),
            new StoredDraft($remaining, $stored->version),
        ));
    }

    public function reset(): void
    {
        $this->drafts = [];
        $this->fingerprints = [];
    }
}
