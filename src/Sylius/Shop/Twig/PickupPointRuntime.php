<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequirement;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\ShipmentPointCheck;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Pickup points of the order summary in the checkout (ADR-0009, decision 15), read-only.
 *
 * The cart may still hold a row for a shipment whose method changed, or a point the channel no longer
 * accepts; the summary shows a point only when it satisfies its method under the rules of
 * PickupPointRequirement, so the customer never confirms an order next to a point that will not be used.
 * Sylius renders the shipment list once per shipment: the whole order is checked on the first call and
 * the other shipments are answered from memory. Only the last order is kept, cleared by kernel.reset.
 *
 * @internal
 */
final class PickupPointRuntime implements RuntimeExtensionInterface, ResetInterface
{
    private ?int $orderId = null;

    /** @var array<int, ShipmentPointCheck> */
    private array $checks = [];

    public function __construct(private readonly PickupPointRequirement $requirement)
    {
    }

    /**
     * The valid point of a shipment, for its line in the order summary.
     *
     * @param ShipmentInterface $shipment shipment listed by the summary
     *
     * @return ShipmentPointCheck|null the check with a point and no violation; null when there is
     *                                 nothing to show (no point method, no point, or an invalid point)
     */
    public function summaryPointOf(ShipmentInterface $shipment): ?ShipmentPointCheck
    {
        $shipmentId = $shipment->getId();
        $order = $shipment->getOrder();
        $orderId = $order?->getId();
        if (null === $shipmentId || null === $order || !is_int($orderId)) {
            return null;
        }

        if ($orderId !== $this->orderId) {
            $this->checks = $this->requirement->checkOrder($order);
            $this->orderId = $orderId;
        }

        $check = $this->checks[$shipmentId] ?? null;

        return null !== $check && null !== $check->point && null === $check->reason ? $check : null;
    }

    public function reset(): void
    {
        $this->orderId = null;
        $this->checks = [];
    }
}
