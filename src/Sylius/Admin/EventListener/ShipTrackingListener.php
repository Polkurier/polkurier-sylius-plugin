<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\EventListener;

use Polkurier\SyliusPlugin\Application\Tracking\ResolveTrackingWaybill;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Shipping\Model\ShipmentInterface;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Fills an empty Sylius tracking code with the Polkurier waybill just before a shipment is shipped (R6c, ADR-0013 F10).
 *
 * The admin "Ship" form rendered before the waybill was copied (R6 S4) submits an empty field; without this the
 * Sylius flush would wipe the number and the shipment confirmation e-mail would go out without it. The value is set
 * on the managed entity, so it joins the flush Sylius performs after the transition (a DBAL update here would be
 * overwritten). A tracking code the admin typed is never replaced and costs no query. Which waybill is chosen is
 * decided by ResolveTrackingWaybill; this class is only the Sylius hook.
 *
 * Two entry points, same work:
 * - `sylius.shipment.pre_ship`: the resource controller event of both admin ship routes, fired after the form is
 *   bound and before the transition, whatever state machine adapter the shop uses (by construction; winzou is not
 *   installed in the test application);
 * - `workflow.sylius_shipment.transition.ship`: every other path through the Symfony Workflow adapter (the Sylius
 *   default), such as the API. With winzou those paths get no fill; the API never clears the field anyway.
 * In the panel on the default adapter both run; the second one finds the field filled or reads again for nothing.
 *
 * @internal
 */
final class ShipTrackingListener
{
    public function __construct(private readonly ResolveTrackingWaybill $resolveWaybill)
    {
    }

    /**
     * Admin ship form: fills the field bound from a stale form before Sylius applies the transition.
     */
    public function onPreShip(ResourceControllerEvent $event): void
    {
        $this->fill($event->getSubject());
    }

    /**
     * Any `ship` transition through the Symfony Workflow adapter.
     */
    public function onTransition(TransitionEvent $event): void
    {
        $this->fill($event->getSubject());
    }

    private function fill(mixed $shipment): void
    {
        if (!$shipment instanceof ShipmentInterface || '' !== trim((string) $shipment->getTracking())) {
            return;
        }

        $id = $shipment->getId();
        if (!is_int($id)) {
            return;
        }

        $waybill = ($this->resolveWaybill)($id);
        if (null !== $waybill) {
            $shipment->setTracking($waybill);
        }
    }
}
