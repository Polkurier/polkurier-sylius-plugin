<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent pickup point of a Sylius shipment (table polkurier_shipment_pickup_point, ADR-0009).
 *
 * A separate table with a unique foreign key to sylius_shipment, removed together with the shipment,
 * so the plugin does not override the Sylius Shipment model of the shop. The point is kept as plain
 * columns (a display snapshot, no coordinates or raw API data) and rebuilt as a PickupPoint value on
 * read. Written by the checkout use case through ShipmentPickupPointRepository::saveForCartShipment()
 * under a lock of the order; read by the checkout validation, the order summary and the admin order page.
 *
 * @internal
 */
class ShipmentPickupPoint implements ShipmentPickupPointInterface
{
    use TimestampableTrait;

    private ?int $id = null;

    private ?ShipmentInterface $shipment = null;

    private ?string $provider = null;

    private ?string $pointId = null;

    private ?string $name = null;

    private ?string $street = null;

    private ?string $city = null;

    private ?string $postcode = null;

    private ?string $countryCode = null;

    private bool $cashOnDelivery = false;

    private ?ApiEnvironment $environment = null;

    private bool $simulated = false;

    private ?\DateTimeImmutable $verifiedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getShipment(): ?ShipmentInterface
    {
        return $this->shipment;
    }

    public function setShipment(ShipmentInterface $shipment): void
    {
        if (null !== $this->id && null !== $this->shipment && $this->shipment !== $shipment) {
            throw new \LogicException('A shipment pickup point cannot be moved to another shipment.');
        }

        $this->shipment = $shipment;
    }

    public function getPoint(): ?PickupPoint
    {
        if (null === $this->provider || null === $this->pointId || null === $this->name || null === $this->city || null === $this->countryCode) {
            return null;
        }

        return new PickupPoint(
            $this->provider,
            $this->pointId,
            $this->name,
            $this->street ?? '',
            $this->city,
            $this->postcode ?? '',
            $this->countryCode,
            $this->cashOnDelivery,
        );
    }

    public function getEnvironment(): ?ApiEnvironment
    {
        return $this->environment;
    }

    public function isSimulated(): bool
    {
        return $this->simulated;
    }

    public function getVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->verifiedAt;
    }

    public function choose(PickupPoint $point, ApiEnvironment $environment, bool $simulated, \DateTimeImmutable $verifiedAt): void
    {
        $this->provider = $point->getProvider();
        $this->pointId = $point->getId();
        $this->name = $point->getName();
        $this->street = $point->getStreet();
        $this->city = $point->getCity();
        $this->postcode = $point->getPostcode();
        $this->countryCode = $point->getCountryCode();
        $this->cashOnDelivery = $point->acceptsCashOnDelivery();
        $this->environment = $environment;
        $this->simulated = $simulated;
        $this->verifiedAt = $verifiedAt;
    }
}
