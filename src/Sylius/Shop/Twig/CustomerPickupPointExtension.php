<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the pickup points of an order's shipments to the shop account order page and the e-mail fragment (ADR-0035),
 * so the customer sees where to collect the parcel after placing the order. The lookup is lazy and lives in
 * CustomerPickupPointRuntime, which is only built when a template asks for it.
 *
 * polkurier_sylius_customer_pickup_points answers only the logged-in shop customer who owns the order (K8).
 * polkurier_sylius_customer_pickup_points_for_email skips that check for the e-mail fragment; it must only be used in
 * e-mails to the order's customer. polkurier_sylius_customer_pickup_point_brand gives the network logo (K13).
 *
 * @internal
 */
final class CustomerPickupPointExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_customer_pickup_points', [CustomerPickupPointRuntime::class, 'pointsOf']),
            new TwigFunction('polkurier_sylius_customer_pickup_points_for_email', [CustomerPickupPointRuntime::class, 'pointsForEmailOf']),
            new TwigFunction('polkurier_sylius_customer_pickup_point_brand', [CustomerPickupPointRuntime::class, 'brandOf']),
        ];
    }
}
