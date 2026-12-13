<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Polkurier\SyliusPlugin\Application\Port\CustomerTrackingReader;
use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Live Polkurier orders of each shipment of an order, for the tracking block of the shop account order page (ADR-0025).
 *
 * Read-only bridge between the shop template and CustomerTrackingReader: the first call for an order reads all its
 * shipments in one query and later calls in the same request are answered from memory, which kernel.reset clears
 * between requests. It never calls the Polkurier API (invariant 1) and does not check who owns the order: use it only
 * on pages Sylius has already authorized for the customer, such as the account order page (invariant 6). Called by
 * OrderTrackingExtension.
 *
 * @internal
 */
final class OrderTrackingRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var array<int, array<int, list<CustomerOrderTracking>>> order id => (shipment id => live orders) */
    private array $orders = [];

    public function __construct(private readonly CustomerTrackingReader $reader)
    {
    }

    /**
     * Live Polkurier orders of every shipment of an already authorized order.
     *
     * @param OrderInterface|null $order order shown on the account page; an unsaved order or null costs no query
     *
     * @return array<int, list<CustomerOrderTracking>> Sylius shipment id => its live orders, oldest first; empty when
     *                                                 the channel has tracking off or nothing was sent yet
     */
    public function trackingOf(?OrderInterface $order): array
    {
        $orderId = $order?->getId();
        if (!is_int($orderId)) {
            return [];
        }

        return $this->orders[$orderId] ??= $this->reader->liveOrdersOfOrder($orderId);
    }

    public function reset(): void
    {
        $this->orders = [];
    }
}
