<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Created orders of one Polkurier account that one `get_label` call can serve (ADR-0028 K14, invariant 6), with the
 * order and parcel counts the merged PDF should hold.
 *
 * Built by BulkLabelGroups; the page renders one form per group. A group larger than `bulk.max_shipments` is split
 * into parts (`part` of `parts`), each its own form.
 *
 * @internal
 */
final readonly class BulkLabelGroup
{
    /**
     * @param string              $key          stable id of the group on the page
     * @param ApiEnvironment|null $environment  environment recorded on the orders; null when unreadable
     * @param bool                $simulated    the orders were created on the mock transport
     * @param list<string>        $channelCodes channels whose orders the group holds
     * @param list<BulkLabelOrder> $orders      eligible orders in selection order
     * @param int                 $part         1-based part number when the group is split
     * @param int                 $parts        number of parts of the group
     */
    public function __construct(
        public string $key,
        public ?ApiEnvironment $environment,
        public bool $simulated,
        public array $channelCodes,
        public array $orders,
        public int $part = 1,
        public int $parts = 1,
    ) {
    }

    /** Orders the merged PDF should hold. */
    public function orderCount(): int
    {
        return \count($this->orders);
    }

    /** Labels the merged PDF should hold (one per waybill). */
    public function parcelCount(): int
    {
        return array_sum(array_map(static fn (BulkLabelOrder $order): int => $order->parcels, $this->orders));
    }
}
