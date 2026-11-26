<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;

/**
 * The pickup point chosen for one Sylius shipment (ADR-0009, decisions 1, 2 and 11). Registered as the
 * Sylius resource "polkurier_sylius.shipment_pickup_point".
 *
 * While the order is a cart the row is the customer's latest choice; whether it still fits the
 * shipment's method, address country and active API environment is decided by the checkout
 * validation, not stored here.
 *
 * @internal
 */
interface ShipmentPickupPointInterface extends ResourceInterface, TimestampableInterface
{
    public function getShipment(): ?ShipmentInterface;

    /**
     * @throws \LogicException when a saved row would move to another shipment
     */
    public function setShipment(ShipmentInterface $shipment): void;

    /**
     * The stored point; null only before the first choose().
     *
     * @throws \Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException when the stored
     *         columns were changed outside the plugin and no longer form a valid point
     */
    public function getPoint(): ?PickupPoint;

    /** API environment whose account confirmed the point; null only before the first choose(). */
    public function getEnvironment(): ?ApiEnvironment;

    /** Whether the point comes from the simulated directory of the `mock` transport (ADR-0009, decision 16). */
    public function isSimulated(): bool;

    /** When the point was last confirmed by the directory; null only before the first choose(). */
    public function getVerifiedAt(): ?\DateTimeImmutable;

    /**
     * Records the customer's choice, replacing any previous point of the shipment.
     *
     * @param PickupPoint        $point       point as returned by the directory
     * @param ApiEnvironment     $environment environment of the account the directory asked
     * @param bool               $simulated   true for a point of the simulated `mock` directory
     * @param \DateTimeImmutable $verifiedAt  when the directory confirmed the point
     */
    public function choose(PickupPoint $point, ApiEnvironment $environment, bool $simulated, \DateTimeImmutable $verifiedAt): void;
}
