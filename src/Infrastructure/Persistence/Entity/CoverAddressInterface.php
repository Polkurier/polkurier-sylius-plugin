<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Address printed on the label instead of the sender's real one (`cover_address`, ADR-0011 P11a), one of
 * several templates of a channel. Registered as the Sylius resource "polkurier_sylius.cover_address".
 *
 * Sending it orders the paid `COVER_ADDRESS_SENDER` service, so a template is never used by default: a
 * channel uses one only when the admin points the channel shipping defaults at it, and a draft can
 * inherit, choose another or explicitly send none. No country and no point: the API block has neither,
 * and the address is always Polish (WireLimits, SDK OrderValidator). Holds personal data; never logged.
 *
 * Versioned (Doctrine optimistic lock): an admin save based on an outdated version is refused (SEC-19).
 *
 * @internal
 */
interface CoverAddressInterface extends ResourceInterface, TimestampableInterface, VersionedInterface
{
    public function getChannel(): ?ChannelInterface;

    /**
     * @throws \LogicException when a saved template would move to another channel (an unsaved one may change)
     */
    public function setChannel(ChannelInterface $channel): void;

    /** Label shown to the admin, unique in the channel; never sent to the API. */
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

    public function getEmail(): ?string;

    public function setEmail(?string $email): void;

    public function getPhone(): ?string;

    public function setPhone(?string $phone): void;
}
