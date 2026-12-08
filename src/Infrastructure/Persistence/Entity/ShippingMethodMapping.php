<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Polkurier\SyliusPlugin\Domain\Carrier\Carrier;
use Polkurier\SyliusPlugin\Domain\Carrier\InvalidCarrierException;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Shipping\Model\ShippingMethodInterface;
use Sylius\Resource\Model\TimestampableTrait;

/**
 * Persistent mapping of a Sylius shipping method in a channel to a Polkurier service delivering to a
 * pickup point or, since ADR-0011 P8, to the door (table polkurier_shipping_method_mapping, ADR-0008
 * decisions 1-3).
 *
 * One row per (channel, shipping method), bound by foreign keys and removed with either of them, so
 * a method or channel re-created under the same code does not inherit the mapping. Channel and
 * method never change after creation; the service can. The map widget provider is not stored: it is
 * derived from the service code by PointServiceRegistry when read. `requires_point` is derived by the
 * admin form from the catalog snapshots when the service is assigned (never chosen by the admin) and
 * tells the shop checkout whether the method needs a pickup point; it defaults to true, the
 * fail-closed reading. Written by the admin panel, read by the shop checkout (R4b) through the repository.
 *
 * The version (OptimisticLockVersionTrait) is a Doctrine optimistic lock (SEC-19): the admin form posts the version
 * it was opened with, so a save based on values another administrator has meanwhile changed fails instead of
 * silently overwriting them.
 *
 * @internal
 */
class ShippingMethodMapping implements ShippingMethodMappingInterface
{
    use OptimisticLockVersionTrait;
    use TimestampableTrait;

    private ?int $id = null;

    private ?ChannelInterface $channel = null;

    private ?ShippingMethodInterface $shippingMethod = null;

    private ?string $serviceCode = null;

    private ?string $serviceName = null;

    private bool $requiresPoint = true;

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
        // Only a saved mapping is fixed; an unsaved one is a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->channel && $this->channel !== $channel) {
            throw new \LogicException('A shipping method mapping cannot be moved to another channel.');
        }

        $this->channel = $channel;
    }

    public function getShippingMethod(): ?ShippingMethodInterface
    {
        return $this->shippingMethod;
    }

    public function setShippingMethod(ShippingMethodInterface $shippingMethod): void
    {
        // Only a saved mapping is fixed; an unsaved one is a draft the admin form may re-target.
        if (null !== $this->id && null !== $this->shippingMethod && $this->shippingMethod !== $shippingMethod) {
            throw new \LogicException('A shipping method mapping cannot be moved to another shipping method.');
        }

        $this->shippingMethod = $shippingMethod;
    }

    public function getServiceCode(): ?string
    {
        return $this->serviceCode;
    }

    public function getServiceName(): ?string
    {
        return $this->serviceName;
    }

    public function requiresPoint(): bool
    {
        return $this->requiresPoint;
    }

    public function assignService(string $code, string $name, bool $requiresPoint = true): void
    {
        try {
            new Carrier($code, $name);
        } catch (InvalidCarrierException $invalid) {
            throw new \InvalidArgumentException('Invalid Polkurier service for a shipping method mapping.', 0, $invalid);
        }

        $this->serviceCode = $code;
        $this->serviceName = $name;
        $this->requiresPoint = $requiresPoint;
    }
}
