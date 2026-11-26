<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PointMethodResolver;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Lets the shipping step template render a pickup point block only under the point methods of the
 * order's channel (ADR-0009, decision 5), backed by PointMethodResolver, which reads each method's
 * mapping once per request; and lets the order summary show the valid point of each shipment
 * (decision 15), done lazily by PickupPointRuntime.
 *
 * @internal
 */
final class PickupPointExtension extends AbstractExtension
{
    public function __construct(private readonly PointMethodResolver $methods)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_is_point_method', $this->isPointMethod(...)),
            new TwigFunction('polkurier_sylius_summary_pickup_point', [PickupPointRuntime::class, 'summaryPointOf']),
        ];
    }

    /**
     * Tells whether a shipping method delivers to a pickup point in a channel.
     *
     * @param string|null $channelCode channel of the order
     * @param string|null $methodCode  shipping method offered for a shipment
     */
    public function isPointMethod(?string $channelCode, ?string $methodCode): bool
    {
        return null !== $channelCode && null !== $methodCode && null !== $this->methods->resolve($channelCode, $methodCode);
    }
}
