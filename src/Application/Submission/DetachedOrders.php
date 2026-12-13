<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * The live detached orders of one Sylius shipment (ADR-0024): earlier Polkurier orders that stay `created`,
 * `cancelling` or `cancel_unknown` on inactive rows after the admin started an additional parcel.
 *
 * Returned by ShipmentSubmissionStore::detachedOrdersOf(). `orders` holds the readable rows, oldest first, for the
 * admin panel; `count` counts every live detached row including those that cannot be read (a state or environment
 * written by a later version), so the guards built on it (cash on delivery, insurance, the confirmation of a new
 * order) stay conservative instead of treating an unreadable order as absent.
 *
 * @internal
 */
final class DetachedOrders
{
    /**
     * @param list<ShipmentRecord> $orders readable detached orders, oldest first, each with `detached` = true
     * @param int                  $count  number of live detached rows, readable or not
     *
     * @throws \InvalidArgumentException when $count is smaller than the number of readable orders
     */
    public function __construct(
        public readonly array $orders = [],
        public readonly int $count = 0,
    ) {
        if ($count < \count($orders)) {
            throw new \InvalidArgumentException('The count includes every readable detached order.');
        }
    }

    /** True when the shipment has no live detached order, readable or not. */
    public function isEmpty(): bool
    {
        return 0 === $this->count;
    }
}
