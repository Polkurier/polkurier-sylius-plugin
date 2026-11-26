<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Raised when a shipment request is assembled from structurally wrong parts (a programming error),
 * not when its values break API rules — those are reported by ShipmentRequestValidator.
 *
 * The message names only the field, never a value: requests carry personal data.
 *
 * @internal
 */
final class InvalidShipmentRequestException extends \InvalidArgumentException
{
    public static function forField(string $field): self
    {
        return new self(sprintf('Invalid Polkurier shipment request: field "%s" is malformed.', $field));
    }
}
