<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;

/**
 * Default sender of a channel as returned by ShippingConfiguration: the admin label and the address
 * as a domain Party. Holds the merchant's personal data; Party masks it in dumps.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ConfiguredSender
{
    /**
     * @param string $name  admin label of the sender, never sent to the API
     * @param Party       $party          sender address, with the drop-off point id when the sender has one
     * @param string|null $pointProvider  provider of the drop-off point (PointServiceRegistry::SENDER_SERVICES), null without a point (P10)
     * @param bool        $pointConfirmed whether the admin confirmed the point with `get_courier_point` since it was last changed,
     *                                    in the channel's current transport and environment
     */
    public function __construct(
        public readonly string $name,
        public readonly Party $party,
        public readonly ?string $pointProvider = null,
        public readonly bool $pointConfirmed = false,
    ) {
    }
}
