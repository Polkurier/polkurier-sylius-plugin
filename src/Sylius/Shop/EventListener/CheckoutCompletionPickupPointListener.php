<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\EventListener;

use Doctrine\Persistence\ObjectManager;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentPickupPointRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequiredException;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequirement;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointViolation;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointViolationReason;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PointMethodResolver;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Event\TransitionEvent;

/**
 * Pickup points at the `complete` transition of the Sylius checkout workflow (ADR-0009, decisions 9 and 11).
 *
 * - Safeguard (layer 4): refuses the transition when a point method has no valid point. The shop and API
 *   validation stop such an order earlier with a message; this only catches code paths that complete an
 *   order without them. A guard is not used: the checkout resolver asks it on every checkout page and would
 *   redirect in a loop.
 * - Clean-up: removes the points kept for shipments whose final method needs none. The removal joins the
 *   flush that persists the completed order, so a failed completion keeps them.
 *
 * Listens to Symfony Workflow events, so both work only with the `symfony_workflow` state machine adapter
 * (the Sylius default); with winzou the validation layers still apply.
 *
 * @internal
 */
final class CheckoutCompletionPickupPointListener
{
    /**
     * @param ShipmentPickupPointRepositoryInterface<ShipmentPickupPointInterface> $points
     */
    public function __construct(
        private readonly PickupPointRequirement $requirement,
        private readonly PointMethodResolver $methods,
        private readonly ShipmentPickupPointRepositoryInterface $points,
        private readonly ObjectManager $manager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Aborts the completion of an order that does not meet the pickup point requirement.
     *
     * @throws PickupPointRequiredException when a shipment with a point method has no valid point
     */
    public function refuseCompletionWithoutPoint(TransitionEvent $event): void
    {
        $order = $event->getSubject();
        if (!$order instanceof OrderInterface) {
            return;
        }

        $violations = $this->requirement->violations($order);
        if ([] === $violations) {
            return;
        }

        $reasons = array_map(static fn (PickupPointViolation $violation) => $violation->reason, $violations);
        $this->logger->error('Checkout completion refused: pickup point requirement not met.', [
            'order_id' => $order->getId(),
            'reasons' => array_values(array_unique(array_map(static fn (PickupPointViolationReason $reason): string => $reason->value, $reasons))),
        ]);

        throw PickupPointRequiredException::forReasons($reasons);
    }

    /**
     * Schedules the removal of the points of shipments whose method is not a point method; the caller of
     * the transition flushes it with the order.
     */
    public function discardUnusedPoints(CompletedEvent $event): void
    {
        $order = $event->getSubject();
        $channelCode = $order instanceof OrderInterface ? $order->getChannel()?->getCode() : null;
        if (!$order instanceof OrderInterface || null === $channelCode || null === $order->getId()) {
            return;
        }

        $stored = $this->points->findByOrder($order);
        if ([] === $stored) {
            return;
        }

        foreach ($order->getShipments() as $shipment) {
            $row = $stored[$shipment->getId()] ?? null;
            if (null === $row) {
                continue;
            }

            $methodCode = $shipment->getMethod()?->getCode();
            if (null === $methodCode || null === $this->methods->resolve($channelCode, $methodCode)) {
                $this->manager->remove($row);
            }
        }
    }
}
