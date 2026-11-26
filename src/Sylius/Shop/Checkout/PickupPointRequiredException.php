<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

/**
 * Thrown when an order reaches the checkout `complete` transition with a point method lacking a valid
 * pickup point, i.e. some code path completed it without the checkout validation (ADR-0009, decision 9,
 * layer 4). Aborts the transition; the message carries no order or customer data.
 *
 * @internal
 */
final class PickupPointRequiredException extends \RuntimeException
{
    /**
     * @param list<PickupPointViolationReason> $reasons
     */
    public static function forReasons(array $reasons): self
    {
        $values = array_values(array_unique(array_map(static fn (PickupPointViolationReason $reason): string => $reason->value, $reasons)));

        return new self(sprintf('The order cannot be completed: a shipment with a pickup point method has no valid pickup point (%s).', implode(', ', $values)));
    }
}
