<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

/**
 * What the bulk page was asked to show (ADR-0028 K1, K3): the normalized ids from the URL, the mode and either the
 * loaded shipments or the reason nothing was loaded.
 *
 * Built by BulkSelectionLoader. In orders mode `ids` are Sylius order ids (the order list bulk action); in labels mode
 * they are `polkurier_shipment` row ids (the Zlecenia list bulk action, `source=shipments`), and the page offers only
 * the combined labels of those rows. Holds ids and ORM shipments only.
 *
 * @internal
 */
final readonly class BulkSelection
{
    /** Source value of the Zlecenia list bulk action: ids are `polkurier_shipment` row ids. */
    public const SOURCE_SHIPMENTS = 'shipments';

    /** Source value of the order list bulk action (and the default): ids are Sylius order ids. */
    public const SOURCE_ORDERS = 'orders';

    /** Nothing was selected (or no id was valid). */
    public const REFUSAL_EMPTY = 'empty';

    /** More ids or shipments than `bulk.max_shipments`: nothing was loaded (K3). */
    public const REFUSAL_TOO_MANY = 'too_many';

    /**
     * @param list<int>                  $ids       normalized ids (positive, distinct, in URL order)
     * @param string                     $source    SOURCE_ORDERS or SOURCE_SHIPMENTS
     * @param list<BulkSelectedShipment> $shipments loaded shipments in selection order; empty with a refusal
     * @param string|null                $refusal   REFUSAL_EMPTY or REFUSAL_TOO_MANY, null when shipments were loaded
     * @param int                        $limit     `bulk.max_shipments`, for the refusal message
     */
    public function __construct(
        public array $ids,
        public string $source,
        public array $shipments,
        public ?string $refusal,
        public int $limit,
    ) {
    }

    /** Whether the page offers only the combined labels and protocol of the selected Polkurier rows (no create section). */
    public function isLabelsMode(): bool
    {
        return self::SOURCE_SHIPMENTS === $this->source;
    }

    /**
     * Query parameters that lead back to this selection (ids only), for redirects and links.
     *
     * @return array{ids: list<int>, source: string}
     */
    public function routeParameters(): array
    {
        return ['ids' => $this->ids, 'source' => $this->source];
    }

    /**
     * The same selection narrowed to the given shipments (ids, source, limit and refusal are kept), so work that
     * needs only some rows, such as building drafts for the ticked ones, does not touch the rest. Ids that are not
     * shipments of the selection are ignored; the order of the selection is kept.
     *
     * @param list<int> $shipmentIds shipment ids to keep
     */
    public function only(array $shipmentIds): self
    {
        $keep = array_flip($shipmentIds);

        return new self(
            $this->ids,
            $this->source,
            array_values(array_filter($this->shipments, static fn (BulkSelectedShipment $shipment): bool => isset($keep[$shipment->shipmentId]))),
            $this->refusal,
            $this->limit,
        );
    }

    /** The loaded shipment with the given id, or null when it is not part of the selection. */
    public function shipment(int $shipmentId): ?BulkSelectedShipment
    {
        foreach ($this->shipments as $shipment) {
            if ($shipment->shipmentId === $shipmentId) {
                return $shipment;
            }
        }

        return null;
    }
}
