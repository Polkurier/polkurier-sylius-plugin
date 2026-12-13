<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the live Polkurier orders of an order's shipments to the shop account order page (ADR-0025), so the tracking
 * block can show the status, waybill numbers and carrier link of each parcel. The lookup is lazy and lives in
 * OrderTrackingRuntime, which is only built when a template asks for it. The function does not authorize: templates may
 * call it only on pages Sylius has already authorized for the customer.
 *
 * @internal
 */
final class OrderTrackingExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_order_tracking', [OrderTrackingRuntime::class, 'trackingOf']),
        ];
    }
}
