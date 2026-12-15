<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Shipment;

use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentEvent;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;

/**
 * No-op ShipmentEvents (audit ARCH-12): the constructor default of the shipment use cases, like `new NullLogger()`.
 *
 * Application layer. Keeps the use cases constructible without the Symfony adapter (unit tests, a container that does
 * not wire the port) and makes publishing optional by design: dropping an event is the documented behaviour without
 * listeners.
 *
 * @internal
 */
final class NullShipmentEvents implements ShipmentEvents
{
    public function publish(ShipmentEvent $event): void
    {
    }
}
