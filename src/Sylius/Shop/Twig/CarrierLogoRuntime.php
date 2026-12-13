<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Polkurier\SyliusPlugin\Domain\Carrier\CarrierBrand;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShippingMethodMappingRepositoryInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Carrier brand of each shipping method offered in the shop checkout, for the logo next to the method
 * (ADR-0020).
 *
 * Logos are shown only in channels whose shipping defaults turn them on (off by default). The brand follows
 * from the Polkurier service of the method's mapping in the order's channel, so a method mapped differently
 * in two channels shows each channel its own logo, and a method without a mapping or with a service of no
 * known brand shows none. The shipping step renders every method of a shipment and the order summary every
 * shipment of the order: the first lookup reads all mappings of the channel in one query and the rest are answered from memory, which
 * kernel.reset clears between requests. Read-only; collaborates with ShippingMethodMappingRepositoryInterface
 * and CarrierBrand, and is called by CarrierLogoExtension.
 *
 * @internal
 */
final class CarrierLogoRuntime implements RuntimeExtensionInterface, ResetInterface
{
    /** @var array<string, array<string, string>> channel code => (shipping method code => service code) */
    private array $serviceCodes = [];

    /**
     * @param ShippingMethodMappingRepositoryInterface<ShippingMethodMappingInterface> $mappings
     */
    public function __construct(private readonly ShippingMethodMappingRepositoryInterface $mappings)
    {
    }

    /**
     * Brand whose logo the checkout shows next to a shipping method.
     *
     * @param string|null $channelCode        channel of the order; null when the template cannot tell it
     * @param string|null $shippingMethodCode shipping method offered for a shipment
     *
     * @return CarrierBrand|null null when either code is missing, the channel leaves carrier logos off, the
     *                           method has no mapping in the channel, or its Polkurier service belongs to no
     *                           bundled brand
     */
    public function logoOf(?string $channelCode, ?string $shippingMethodCode): ?CarrierBrand
    {
        if (null === $channelCode || '' === $channelCode || null === $shippingMethodCode || '' === $shippingMethodCode) {
            return null;
        }

        $this->serviceCodes[$channelCode] ??= $this->mappings->findCarrierLogoServiceCodesByChannelCode($channelCode);
        $serviceCode = $this->serviceCodes[$channelCode][$shippingMethodCode] ?? null;

        return null === $serviceCode ? null : CarrierBrand::forServiceCode($serviceCode);
    }

    public function reset(): void
    {
        $this->serviceCodes = [];
    }
}
