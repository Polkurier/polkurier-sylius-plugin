<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentPickupPointRepositoryInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Pickup points of the admin order page (ADR-0009, decision 15), read-only.
 *
 * Sylius renders the shipment hook once per shipment; this runtime reads the points of the whole
 * order in one query on the first call and answers the other shipments of that order from memory.
 * Only the last order is kept, and kernel.reset clears it between requests of a long-running worker.
 * Reads the database only, never the API, and never fails on a row edited outside the plugin.
 *
 * @internal
 */
final class OrderPickupPointRuntime implements RuntimeExtensionInterface, ResetInterface
{
    private ?int $orderId = null;

    /** @var array<int, ShipmentPickupPointInterface> */
    private array $rows = [];

    /**
     * @param ShipmentPickupPointRepositoryInterface<ShipmentPickupPointInterface> $points
     */
    public function __construct(private readonly ShipmentPickupPointRepositoryInterface $points)
    {
    }

    /**
     * The point stored for a shipment of a placed order, for the shipment row of the admin order page.
     *
     * @param ShipmentInterface $shipment shipment rendered by the page
     *
     * @return StoredPickupPointView|null null when the shipment has no stored point
     */
    public function pointOf(ShipmentInterface $shipment): ?StoredPickupPointView
    {
        $shipmentId = $shipment->getId();
        $order = $shipment->getOrder();
        $orderId = $order?->getId();
        if (null === $shipmentId || null === $order || !is_int($orderId)) {
            return null;
        }

        if ($orderId !== $this->orderId) {
            $this->rows = $this->points->findByOrder($order);
            $this->orderId = $orderId;
        }

        $row = $this->rows[$shipmentId] ?? null;
        if (null === $row) {
            return null;
        }

        try {
            $point = $row->getPoint();
        } catch (InvalidPickupPointException) {
            $point = null;
        }

        return new StoredPickupPointView($point, $row->isSimulated(), $row->getEnvironment());
    }

    public function reset(): void
    {
        $this->orderId = null;
        $this->rows = [];
    }
}
