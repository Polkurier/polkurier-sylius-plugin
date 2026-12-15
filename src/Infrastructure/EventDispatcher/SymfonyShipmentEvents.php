<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\EventDispatcher;

use Polkurier\SyliusPlugin\Application\Port\Event\ShipmentEvent;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEvents;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * ShipmentEvents adapter on the application's event dispatcher (audit ARCH-12).
 *
 * Infrastructure layer, registered as `polkurier_sylius.shipment_events` and aliased to the port. It dispatches the
 * event object itself, so with the Symfony dispatcher a listener subscribes by the event class
 * (`#[AsEventListener(event: ShipmentCreated::class)]` or a subscriber keyed by the class name). The transition is
 * already committed when an event arrives here, so any \Throwable from a listener is caught and logged on the
 * `polkurier` channel with the exception and event class only: a listener's message may quote data the plugin must not
 * log, and its failure must not turn a recorded transition into an error page or a failed cron item.
 *
 * @internal
 */
final class SymfonyShipmentEvents implements ShipmentEvents
{
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function publish(ShipmentEvent $event): void
    {
        try {
            $this->dispatcher->dispatch($event);
        } catch (\Throwable $exception) {
            $this->logger->error('Polkurier shipment event listener failed.', [
                'event' => $event::class,
                'exception_class' => get_debug_type($exception),
            ]);
        }
    }
}
