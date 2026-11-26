<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Factory;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Factory\FactoryInterface;

/**
 * Resource factory of "polkurier_sylius.shipping_method_mapping" (ADR-0008, decision 11).
 *
 * createForChannel() serves the create URL with a channel code: it preselects the channel in the
 * mapping form (ADR-0010, decision 2). Until the mapping is saved the form may still re-target it to
 * another channel; once saved, channel and shipping method are fixed.
 *
 * @implements FactoryInterface<ShippingMethodMappingInterface>
 *
 * @internal
 */
final class ShippingMethodMappingFactory implements FactoryInterface
{
    /**
     * @param class-string<ShippingMethodMappingInterface> $className resource model class
     */
    public function __construct(private readonly string $className)
    {
    }

    public function createNew(): ShippingMethodMappingInterface
    {
        return new $this->className();
    }

    /** New, unsaved mapping with the given channel preselected. */
    public function createForChannel(ChannelInterface $channel): ShippingMethodMappingInterface
    {
        $mapping = $this->createNew();
        $mapping->setChannel($channel);

        return $mapping;
    }
}
