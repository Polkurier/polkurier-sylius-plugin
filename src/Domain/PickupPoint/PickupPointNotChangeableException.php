<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\PickupPoint;

/**
 * Raised when a pickup point may no longer be chosen for a shipment: the shipment is gone or its order
 * has left the cart, so the point of a placed order stays frozen (ADR-0009, decision 11).
 *
 * Checked under a lock of the order row, so a checkout completing in parallel cannot slip a change in
 * between the check and the write.
 *
 * @internal
 */
final class PickupPointNotChangeableException extends \RuntimeException
{
    public static function shipmentNotFound(): self
    {
        return new self('The pickup point cannot be changed: the shipment does not exist.');
    }

    public static function orderNotInCart(): self
    {
        return new self('The pickup point cannot be changed: the order is no longer a cart.');
    }
}
