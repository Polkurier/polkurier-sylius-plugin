<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Exception;

/**
 * Thrown by a SyliusShipmentShipper that can no longer work in this process, e.g. after a failure closed the Doctrine
 * entity manager (ADR-0034 invariant 7). ApplyShipRule ends the cron run instead of failing every next shipment.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ShipperUnusable extends \RuntimeException
{
}
