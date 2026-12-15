<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the live Polkurier orders of an order's shipments to the shop account order page and the shipment e-mail
 * fragment (ADR-0025), so they can show the status, waybill numbers and carrier link of each parcel. The lookup is lazy
 * and lives in OrderTrackingRuntime, which is only built when a template asks for it.
 *
 * polkurier_sylius_order_tracking answers only the logged-in shop customer who owns the order (invariant 6).
 * polkurier_sylius_order_tracking_for_email skips that check for the e-mail fragment, which is rendered with nobody
 * logged in; it must only be used where the order is already authorised, i.e. in e-mails to the order's customer.
 *
 * @internal
 */
final class OrderTrackingExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_order_tracking', [OrderTrackingRuntime::class, 'trackingOf']),
            new TwigFunction('polkurier_sylius_order_tracking_for_email', [OrderTrackingRuntime::class, 'trackingForEmailOf']),
        ];
    }
}
