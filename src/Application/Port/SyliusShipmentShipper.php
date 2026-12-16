<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Exception\ShipperUnusable;

/**
 * Port that applies the Sylius `ship` transition to one shipment and sends its confirmation e-mail (ADR-0034).
 *
 * Application layer; the adapter lives in the Sylius layer and works through the Sylius state machine abstraction, so
 * the order shipping state and `fulfilled` follow from the Sylius cascade on any adapter. It is the only place the plugin
 * changes a Sylius state (ADR-0034 invariant 1). The caller holds the shipment lock.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface SyliusShipmentShipper
{
    /**
     * Applies `sylius_shipment.ship` to a freshly read shipment and saves it, when Sylius allows the transition.
     *
     * @param int $shipmentId id of the Sylius shipment
     *
     * @return bool true when the shipment was shipped; false when Sylius refused (missing, not `ready`, order cancelled)
     *
     * @throws ShipperUnusable when this process can no longer ship anything (e.g. the entity manager was closed)
     * @throws \Throwable      when the transition, a listener of the shop or the save failed; nothing was shipped
     */
    public function ship(int $shipmentId): bool;

    /**
     * Sends the Sylius shipment confirmation e-mail of a shipped shipment, the one the admin "Ship" button sends.
     *
     * @param int $shipmentId id of the Sylius shipment
     *
     * @throws \Throwable when the shipment cannot be read or the e-mail cannot be sent
     */
    public function sendShippedEmail(int $shipmentId): void;
}
