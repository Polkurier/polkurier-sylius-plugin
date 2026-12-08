<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Sender address of one channel used for `create_order` and valuation (ADR-0011 D4): several per
 * channel, one default, independent of the API environment. Registered as the Sylius resource
 * "polkurier_sylius.sender".
 *
 * Holds the address in the three-field street model of the domain; the shape rules live in
 * ShipmentRequestValidator and are applied through toParty().
 *
 * Versioned (Doctrine optimistic lock): an admin save based on an outdated version is refused (SEC-19).
 *
 * @internal
 */
interface SenderInterface extends ResourceInterface, TimestampableInterface, ChannelDefaultAwareInterface, VersionedInterface
{
    /**
     * @throws \LogicException when a saved sender would move to another channel (an unsaved one may change)
     */
    public function setChannel(ChannelInterface $channel): void;

    /** Label shown to the admin; never sent to the API. */
    public function getName(): ?string;

    public function setName(?string $name): void;

    public function getCompany(): ?string;

    public function setCompany(?string $company): void;

    public function getPerson(): ?string;

    public function setPerson(?string $person): void;

    public function getStreet(): ?string;

    public function setStreet(?string $street): void;

    public function getHouseNumber(): ?string;

    public function setHouseNumber(?string $houseNumber): void;

    public function getFlatNumber(): ?string;

    public function setFlatNumber(?string $flatNumber): void;

    public function getPostcode(): ?string;

    public function setPostcode(?string $postcode): void;

    public function getCity(): ?string;

    public function setCity(?string $city): void;

    /** ISO 3166-1 alpha-2, PL unless changed. */
    public function getCountryCode(): ?string;

    public function setCountryCode(?string $countryCode): void;

    public function getEmail(): ?string;

    public function setEmail(?string $email): void;

    public function getPhone(): ?string;

    public function setPhone(?string $phone): void;

    /** Optional drop-off point of the sender (`sender.point_id`). */
    public function getPointId(): ?string;

    /** Changing the point id resets the confirmation (label and time). */
    public function setPointId(?string $pointId): void;

    /** Provider of the sender point (a PointServiceRegistry sender provider code); null without a point. */
    public function getPointProvider(): ?string;

    /** Changing the provider resets the confirmation (label and time). */
    public function setPointProvider(?string $pointProvider): void;

    /** Name of the point as the carrier returned it when the point was confirmed; null while unconfirmed. */
    public function getPointLabel(): ?string;

    /** When the point was last confirmed against the carrier; null while unconfirmed. */
    public function getPointConfirmedAt(): ?\DateTimeImmutable;

    /**
     * Transport and environment the point was confirmed in (PointConfirmationScope, e.g. `http:production`);
     * null while unconfirmed.
     */
    public function getPointConfirmedScope(): ?string;

    /** Records that the carrier knows the current (provider, point) pair, under $label, at $at, in $scope. */
    public function confirmPoint(string $label, \DateTimeImmutable $at, string $scope): void;

    /** Whether the point was confirmed in any scope; see isPointConfirmedIn() for the scope that counts. */
    public function isPointConfirmed(): bool;

    /** Whether the point was confirmed in exactly this scope; false for a null scope. */
    public function isPointConfirmedIn(?string $scope): bool;

    /**
     * Domain view of the address for validation and the request mapper; missing values become
     * empty strings, so the validator reports them instead of the constructor failing.
     */
    public function toParty(): Party;
}
