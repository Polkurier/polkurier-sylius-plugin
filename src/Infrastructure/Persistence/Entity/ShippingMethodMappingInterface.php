<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Shipping\Model\ShippingMethodInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\Resource\Model\TimestampableInterface;
use Sylius\Resource\Model\VersionedInterface;

/**
 * Assignment of a Sylius shipping method in one channel to a Polkurier service delivering to a
 * recipient pickup point (ADR-0008) or to the door (ADR-0011 P8). Registered as the Sylius resource
 * "polkurier_sylius.shipping_method_mapping".
 *
 * Versioned (Doctrine optimistic lock): an admin save based on an outdated version is refused (SEC-19).
 *
 * @internal
 */
interface ShippingMethodMappingInterface extends ResourceInterface, TimestampableInterface, VersionedInterface
{
    public function getChannel(): ?ChannelInterface;

    /**
     * @throws \LogicException when a saved mapping would move to another channel (an unsaved one may change)
     */
    public function setChannel(ChannelInterface $channel): void;

    public function getShippingMethod(): ?ShippingMethodInterface;

    /**
     * @throws \LogicException when a saved mapping would move to another shipping method (an unsaved one may change)
     */
    public function setShippingMethod(ShippingMethodInterface $shippingMethod): void;

    /** Polkurier service code (`servicecode`); null only before the first assignService(). */
    public function getServiceCode(): ?string;

    /** Service name as listed by the catalog when the mapping was saved, for display only. */
    public function getServiceName(): ?string;

    /**
     * Whether the shop asks for a pickup point for this method (`requires_point`, ADR-0011 P8). The shop
     * also requires one whenever PointServiceRegistry knows the service, whatever is stored here.
     */
    public function requiresPoint(): bool;

    /**
     * Points the mapping at a Polkurier service.
     *
     * Only checks the shape of the values; whether the service qualifies for the channel is decided
     * by the validator against the catalog snapshots (ADR-0008, decision 8).
     *
     * @param string $code          service code, e.g. `INPOST_PACZKOMAT`
     * @param string $name          display name from the catalog snapshot
     * @param bool   $requiresPoint false only for a service the form derived as a courier service from the snapshots
     *
     * @throws \InvalidArgumentException when the code or name breaks the carrier invariants
     */
    public function assignService(string $code, string $name, bool $requiresPoint = true): void;
}
