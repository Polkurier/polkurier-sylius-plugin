<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * The page of orders OrderQuery returned for one external_* pair (R6 S3).
 *
 * `truncated` is true when the service reports more matching orders than the page holds: the caller cannot
 * then know all of them and must treat the result as ambiguous.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class FoundOrders
{
    /**
     * @param list<FoundOrder> $orders    the orders on the page
     * @param bool             $truncated whether more matching orders exist than were returned
     */
    public function __construct(
        public readonly array $orders,
        public readonly bool $truncated = false,
    ) {
    }

    /** @return list<FoundOrder> */
    public function active(): array
    {
        return array_values(array_filter($this->orders, static fn (FoundOrder $order): bool => !$order->cancelled));
    }

    /** @return list<FoundOrder> */
    public function cancelled(): array
    {
        return array_values(array_filter($this->orders, static fn (FoundOrder $order): bool => $order->cancelled));
    }
}
