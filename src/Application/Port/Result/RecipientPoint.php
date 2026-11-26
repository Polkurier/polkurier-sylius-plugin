<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * A recipient pickup point of a shipment together with where it was confirmed (ADR-0009, ADR-0011 P11).
 *
 * Read from the point the customer chose in the checkout (ShipmentRecipientPoints) or from the point
 * the admin set on the draft (DraftOverrides). The draft sends it only when it still fits the
 * shipment: same network as the mapped service, a simulated point only on the mock transport and the
 * country of the delivery address (RecipientPointRule).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class RecipientPoint
{
    /**
     * @param PickupPoint         $point       snapshot returned by `get_courier_point`
     * @param ApiEnvironment|null $environment environment of the account that confirmed the point; null when unknown
     * @param bool                $simulated   whether the mock transport confirmed the point
     */
    public function __construct(
        public readonly PickupPoint $point,
        public readonly ?ApiEnvironment $environment,
        public readonly bool $simulated,
    ) {
    }
}
