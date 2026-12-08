<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\Parcel;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent parcel template of a channel (table polkurier_parcel_template, ADR-0011 D5).
 *
 * Bound to its channel by a foreign key and removed with it; the channel never changes after
 * creation. Written by the admin panel, read by the shipment draft (P4) through the repository.
 *
 * The version (OptimisticLockVersionTrait) is a Doctrine optimistic lock (SEC-19): the admin form posts the version
 * it was opened with, so a save based on values another administrator has meanwhile changed fails instead of
 * silently overwriting them.
 *
 * @internal
 */
class ParcelTemplate implements ParcelTemplateInterface
{
    use OptimisticLockVersionTrait;
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private ?string $name = null;

    private ShipmentType $shipmentType = ShipmentType::Box;

    private PackType $packType = PackType::Standard;

    private ?int $lengthCm = null;

    private ?int $widthCm = null;

    private ?int $heightCm = null;

    private ?int $weightGrams = null;

    /** True or null, never false: the unique (channel, marker) index allows many nulls. */
    private ?bool $defaultMarker = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getChannel(): ?ChannelInterface
    {
        return $this->channel;
    }

    public function setChannel(ChannelInterface $channel): void
    {
        // Only a saved template is fixed; an unsaved one is a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('A parcel template cannot be moved to another channel.');
        }

        $this->channel = $channel;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getShipmentType(): ShipmentType
    {
        return $this->shipmentType;
    }

    public function setShipmentType(ShipmentType $shipmentType): void
    {
        $this->shipmentType = $shipmentType;
    }

    public function getPackType(): PackType
    {
        return $this->packType;
    }

    public function setPackType(PackType $packType): void
    {
        $this->packType = $packType;
    }

    public function getLengthCm(): ?int
    {
        return $this->lengthCm;
    }

    public function setLengthCm(?int $lengthCm): void
    {
        $this->lengthCm = $lengthCm;
    }

    public function getWidthCm(): ?int
    {
        return $this->widthCm;
    }

    public function setWidthCm(?int $widthCm): void
    {
        $this->widthCm = $widthCm;
    }

    public function getHeightCm(): ?int
    {
        return $this->heightCm;
    }

    public function setHeightCm(?int $heightCm): void
    {
        $this->heightCm = $heightCm;
    }

    public function getWeightGrams(): ?int
    {
        return $this->weightGrams;
    }

    public function setWeightGrams(?int $weightGrams): void
    {
        $this->weightGrams = $weightGrams;
    }

    public function isDefault(): bool
    {
        return true === $this->defaultMarker;
    }

    public function setDefault(bool $default): void
    {
        $this->defaultMarker = $default ? true : null;
    }

    public function toParcel(): Parcel
    {
        return new Parcel(
            $this->lengthCm ?? 0,
            $this->widthCm ?? 0,
            $this->heightCm ?? 0,
            $this->weightGrams ?? 0,
            1,
            $this->packType,
        );
    }
}
