<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent sender address of a channel (table polkurier_sender, ADR-0011 D4).
 *
 * Bound to its channel by a foreign key and removed with it; the channel never changes after
 * creation. Written by the admin panel, read by the shipment draft (P4) through the repository.
 * The record holds personal data of the merchant: it is never logged and __debugInfo of the Party
 * built from it masks the fields.
 *
 * The version (OptimisticLockVersionTrait) is a Doctrine optimistic lock (SEC-19): the admin form posts the version
 * it was opened with, so a save based on values another administrator has meanwhile changed fails instead of
 * silently overwriting them.
 *
 * @internal
 */
class Sender implements SenderInterface
{
    use OptimisticLockVersionTrait;
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private ?string $name = null;

    private ?string $company = null;

    private ?string $person = null;

    private ?string $street = null;

    private ?string $houseNumber = null;

    private ?string $flatNumber = null;

    private ?string $postcode = null;

    private ?string $city = null;

    private ?string $countryCode = 'PL';

    private ?string $email = null;

    private ?string $phone = null;

    private ?string $pointId = null;

    private ?string $pointProvider = null;

    private ?string $pointLabel = null;

    private ?\DateTimeImmutable $pointConfirmedAt = null;

    private ?string $pointConfirmedScope = null;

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
        // Only a saved sender is fixed; an unsaved one is a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('A sender cannot be moved to another channel.');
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

    public function getCompany(): ?string
    {
        return $this->company;
    }

    public function setCompany(?string $company): void
    {
        $this->company = $company;
    }

    public function getPerson(): ?string
    {
        return $this->person;
    }

    public function setPerson(?string $person): void
    {
        $this->person = $person;
    }

    public function getStreet(): ?string
    {
        return $this->street;
    }

    public function setStreet(?string $street): void
    {
        $this->street = $street;
    }

    public function getHouseNumber(): ?string
    {
        return $this->houseNumber;
    }

    public function setHouseNumber(?string $houseNumber): void
    {
        $this->houseNumber = $houseNumber;
    }

    public function getFlatNumber(): ?string
    {
        return $this->flatNumber;
    }

    public function setFlatNumber(?string $flatNumber): void
    {
        $this->flatNumber = $flatNumber;
    }

    public function getPostcode(): ?string
    {
        return $this->postcode;
    }

    public function setPostcode(?string $postcode): void
    {
        $this->postcode = $postcode;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(?string $city): void
    {
        $this->city = $city;
    }

    public function getCountryCode(): ?string
    {
        return $this->countryCode;
    }

    public function setCountryCode(?string $countryCode): void
    {
        $this->countryCode = $countryCode;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $this->email = $email;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): void
    {
        $this->phone = $phone;
    }

    public function getPointId(): ?string
    {
        return $this->pointId;
    }

    public function setPointId(?string $pointId): void
    {
        $pointId = null === $pointId || '' === trim($pointId) ? null : $pointId;
        if ($pointId !== $this->pointId) {
            $this->resetPointConfirmation();
        }
        $this->pointId = $pointId;
    }

    public function getPointProvider(): ?string
    {
        return $this->pointProvider;
    }

    public function setPointProvider(?string $pointProvider): void
    {
        $pointProvider = null === $pointProvider || '' === trim($pointProvider) ? null : $pointProvider;
        if ($pointProvider !== $this->pointProvider) {
            $this->resetPointConfirmation();
        }
        $this->pointProvider = $pointProvider;
    }

    public function getPointLabel(): ?string
    {
        return $this->pointLabel;
    }

    public function getPointConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->pointConfirmedAt;
    }

    public function getPointConfirmedScope(): ?string
    {
        return $this->pointConfirmedScope;
    }

    public function confirmPoint(string $label, \DateTimeImmutable $at, string $scope): void
    {
        $this->pointLabel = $label;
        $this->pointConfirmedAt = $at;
        $this->pointConfirmedScope = $scope;
    }

    public function isPointConfirmed(): bool
    {
        return null !== $this->pointConfirmedAt;
    }

    public function isPointConfirmedIn(?string $scope): bool
    {
        return null !== $scope && $this->isPointConfirmed() && $scope === $this->pointConfirmedScope;
    }

    /** A confirmation belongs to one (provider, point) pair, so a changed pair invalidates it. */
    private function resetPointConfirmation(): void
    {
        $this->pointLabel = null;
        $this->pointConfirmedAt = null;
        $this->pointConfirmedScope = null;
    }

    public function isDefault(): bool
    {
        return true === $this->defaultMarker;
    }

    public function setDefault(bool $default): void
    {
        $this->defaultMarker = $default ? true : null;
    }

    public function toParty(): Party
    {
        return new Party(
            $this->person ?? '',
            new StreetAddress($this->street ?? '', $this->houseNumber ?? '', $this->flatNumber ?? ''),
            $this->postcode ?? '',
            $this->city ?? '',
            $this->countryCode ?? '',
            $this->email ?? '',
            $this->phone ?? '',
            $this->company ?? '',
            $this->pointId,
        );
    }
}
