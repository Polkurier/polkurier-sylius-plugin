<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Event;

/**
 * Marker of the events published through the ShipmentEvents port (audit ARCH-12): ShipmentCreated, ShipmentCancelled,
 * ShipmentDetached and ShipmentStatusChanged.
 *
 * Application layer, public contract. Every event is an immutable value with scalars and dates only, so a listener
 * depends on no internal type of the plugin. Common fields: the Sylius shipment id, the external_order_id of the
 * Polkurier order (the stable key the plugin generated and sent with `create_order`), the Polkurier order number when
 * known, the environment of the order (`sandbox` or `production`), whether the mock transport produced it, the
 * correlation id of the action in the `polkurier` log channel and when the transition was recorded.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentEvent
{
}
