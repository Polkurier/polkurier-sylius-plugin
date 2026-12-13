<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Key of the set of live orders an additional order is confirmed against (ADR-0024 invariant 2, H8).
 *
 * The confirmation page of an additional order lists the shipment's live detached orders and puts this key into its
 * form; CreateShipment computes it again inside the shipment lock from ShipmentSubmissionStore::detachedOrdersOf() and
 * refuses with CreateShipmentRefusal::AdditionalNotAcknowledged when they differ. A form loaded before a detach (or
 * before another order was detached or cancelled) therefore cannot create an order the admin did not see as
 * additional. A SHA-256 over the sorted external_order_ids; it reveals nothing the page does not show.
 *
 * Only readable orders contribute: a live row that cannot be read (E10) has no trusted external_order_id. It still
 * counts in DetachedOrders::$count, so CreateShipment asks for the key whenever such a row exists, and the key of a set
 * holding only unreadable rows is the hash of the empty list.
 *
 * @internal
 */
final class AdditionalOrdersKey
{
    private function __construct()
    {
    }

    /**
     * Key of the given live detached orders of one shipment.
     *
     * @param DetachedOrders $orders live detached orders as read by the store
     *
     * @return string 64 lowercase hex characters; '' when the shipment has no live detached order, readable or not
     */
    public static function of(DetachedOrders $orders): string
    {
        if ($orders->isEmpty()) {
            return '';
        }

        $ids = array_map(static fn (ShipmentRecord $order): string => $order->externalOrderId, $orders->orders);
        sort($ids, \SORT_STRING);

        return hash('sha256', implode("\n", $ids));
    }
}
