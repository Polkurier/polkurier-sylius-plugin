<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

/**
 * Everything the bulk page renders for one selection (ADR-0028 K5, K13, K14): the channel sections of the create
 * part (empty in labels mode), the combined label groups and the orders excluded from them.
 *
 * Built by BulkReviewBuilder without calling the API or writing anything (invariant 1).
 *
 * @internal
 */
final readonly class BulkReview
{
    /**
     * @param BulkSelection            $selection     what was asked for
     * @param list<BulkChannelSection> $sections      create part per channel; empty in labels mode
     * @param list<BulkLabelGroup>     $labelGroups   combined label groups per account
     * @param list<BulkLabelOrder>     $labelExcluded created or ticked orders that cannot join a combined label, with the reason
     * @param bool                     $createEnabled  `polkurier_sylius.order_submission.enabled`
     * @param list<BulkLabelGroup>     $protocolGroups combined handover protocol groups per account (R7b-P2): the orders
     *                                                 of the label groups, split by `bulk.max_shipments` only
     */
    public function __construct(
        public BulkSelection $selection,
        public array $sections,
        public array $labelGroups,
        public array $labelExcluded,
        public bool $createEnabled,
        public array $protocolGroups = [],
    ) {
    }

    /**
     * The review row of the given shipment, or null when it is not in the create part.
     */
    public function row(int $shipmentId): ?BulkReviewRow
    {
        foreach ($this->sections as $section) {
            foreach ($section->rows as $row) {
                if ($row->shipmentId === $shipmentId) {
                    return $row;
                }
            }
        }

        return null;
    }

    /** Rows the admin may tick, over all channels. */
    public function selectableCount(): int
    {
        return array_sum(array_map(static fn (BulkChannelSection $section): int => $section->selectableCount(), $this->sections));
    }

    /** Rows ticked by default, over all channels. */
    public function preselectedCount(): int
    {
        $count = 0;
        foreach ($this->sections as $section) {
            foreach ($section->rows as $row) {
                $count += $row->preselected ? 1 : 0;
            }
        }

        return $count;
    }
}
