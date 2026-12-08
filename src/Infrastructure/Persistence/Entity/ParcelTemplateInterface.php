<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\Parcel;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Parcel template of one channel (ADR-0011 D5): shipment and pack type, dimensions in whole
 * centimetres and a fallback weight in grams, used when the order variants do not all carry a
 * weight. Several per channel, one default. Registered as the Sylius resource
 * "polkurier_sylius.parcel_template".
 *
 * Versioned (Doctrine optimistic lock): an admin save based on an outdated version is refused (SEC-19).
 *
 * @internal
 */
interface ParcelTemplateInterface extends ResourceInterface, TimestampableInterface, ChannelDefaultAwareInterface, VersionedInterface
{
    /**
     * @throws \LogicException when a saved template would move to another channel (an unsaved one may change)
     */
    public function setChannel(ChannelInterface $channel): void;

    /** Label shown to the admin; never sent to the API. */
    public function getName(): ?string;

    public function setName(?string $name): void;

    public function getShipmentType(): ShipmentType;

    public function setShipmentType(ShipmentType $shipmentType): void;

    public function getPackType(): PackType;

    public function setPackType(PackType $packType): void;

    public function getLengthCm(): ?int;

    public function setLengthCm(?int $lengthCm): void;

    public function getWidthCm(): ?int;

    public function setWidthCm(?int $widthCm): void;

    public function getHeightCm(): ?int;

    public function setHeightCm(?int $heightCm): void;

    public function getWeightGrams(): ?int;

    public function setWeightGrams(?int $weightGrams): void;

    /**
     * One parcel built from the template for validation and the draft; missing values become 0,
     * so the validator reports them instead of the constructor failing.
     */
    public function toParcel(): Parcel;
}
