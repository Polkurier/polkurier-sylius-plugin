<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentEvent;

/**
 * Port through which the shipment use cases announce a finished transition of a Polkurier order (audit ARCH-12):
 * created, cancelled, detached for an additional order, status changed.
 *
 * Application layer. CreateShipment, ReconcileShipment, CancelShipment, CheckCancellation, ResolveCancellation,
 * AcknowledgeRemoteCancellation, StartAdditionalOrder and RefreshShipmentStatus publish one event after the store write
 * of the transition succeeded and after the shipment lock was released, synchronously and at most once: there is no
 * outbox, so an event lost to a crash between the write and the publication is not repeated. The default adapter hands
 * the event to the Symfony event dispatcher, so a shop subscribes by the event class; without the adapter the use cases
 * fall back to a no-op implementation.
 *
 * This is not the hook ADR-0027 rejected for the customer e-mail (variant A): the plugin attaches no work of its own to
 * these events and needs none of them to be delivered. A shop that registers no listener pays one event allocation and
 * an empty dispatch; a failing listener is isolated by the adapter and cannot change the outcome of the use case. A
 * listener that must never miss a transition still needs its own durable record (the order list or the stored status).
 * Events carry identifiers, codes and flags only: no recipient data, addresses, request contents or credentials.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShipmentEvents
{
    /**
     * Publishes one event of a transition that has already been recorded.
     *
     * Implementations must not throw: the transition is committed when this is called, and the caller does not expect
     * a failure here. Listener errors are to be caught and logged by the implementation.
     *
     * @param ShipmentEvent $event one of the event classes in `Application\Port\Event`
     */
    public function publish(ShipmentEvent $event): void;
}
