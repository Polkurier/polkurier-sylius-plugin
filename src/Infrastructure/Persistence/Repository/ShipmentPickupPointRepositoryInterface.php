<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPointNotChangeableException;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Storage of the pickup points chosen for shipments (ADR-0009, decisions 1 and 11): the checkout writes
 * them, the checkout validation, the order summary and the admin order page read them. Never calls the API.
 *
 * @template T of ShipmentPickupPointInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface ShipmentPickupPointRepositoryInterface extends RepositoryInterface
{
    /**
     * The point chosen for one shipment, in a single query.
     *
     * @return ShipmentPickupPointInterface|null null when no point was chosen for the shipment
     */
    public function findOneByShipment(ShipmentInterface $shipment): ?ShipmentPickupPointInterface;

    /**
     * Points of all shipments of an order in a single query, so pages listing several shipments do
     * not run one query per shipment.
     *
     * @return array<int, ShipmentPickupPointInterface> keyed by shipment id; shipments without a point are absent
     */
    public function findByOrder(OrderInterface $order): array;

    /**
     * Stores the customer's choice for a shipment of a cart, creating or replacing its row, and commits.
     *
     * Runs in its own transaction holding a write lock on the order and shipment rows: the order state
     * is re-read under the lock, so a choice racing a checkout completion either lands before it or is
     * refused, and two parallel choices for the same cart are applied one after the other. Call it
     * outside any open transaction and after the API lookup, so the lock is held only for the write.
     * Flushes the entity manager, as every Doctrine write of the request does.
     *
     * @param ShipmentInterface  $shipment    managed shipment of the customer's cart (ownership checked by the caller)
     * @param PickupPoint        $point       point confirmed by the pickup point directory
     * @param ApiEnvironment     $environment environment of the account the directory asked
     * @param bool               $simulated   true for a point of the simulated `mock` directory
     * @param \DateTimeImmutable $verifiedAt  when the directory confirmed the point
     *
     * @throws PickupPointNotChangeableException when the shipment no longer exists or its order left the cart state;
     *                                           nothing is written and the entity manager stays usable
     */
    public function saveForCartShipment(
        ShipmentInterface $shipment,
        PickupPoint $point,
        ApiEnvironment $environment,
        bool $simulated,
        \DateTimeImmutable $verifiedAt,
    ): ShipmentPickupPointInterface;
}
