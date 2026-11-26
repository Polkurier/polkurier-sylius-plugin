<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Query;

use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;

/**
 * What LabelProvider fetches the label of (R7, ADR-0015).
 *
 * The Polkurier order number recorded on the shipment, validated against SubmittedOrder::ORDER_NUMBER_PATTERN before
 * anything is sent (it also names the downloaded file). `description` is the frozen parcel description of the create
 * attempt: only the mock transport reads it, for its `[mock:label-*]` markers; the http adapter ignores it.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class LabelTarget
{
    /**
     * @param string $orderNumber Polkurier order number (`orderno`) of the created order
     * @param string $description frozen description of the create attempt, read by the mock transport only
     *
     * @throws \InvalidArgumentException when the order number has an unexpected shape
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly string $description = '',
    ) {
        if (1 !== preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $orderNumber)) {
            throw new \InvalidArgumentException('The order number has an unexpected shape.');
        }
    }
}
