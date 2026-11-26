<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function of the admin order page showing the pickup point of a shipment (ADR-0009, decision 15).
 * The work is done lazily by OrderPickupPointRuntime, so registering the extension costs no query on
 * the pages that never call it.
 *
 * @internal
 */
final class OrderPickupPointExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_order_pickup_point', [OrderPickupPointRuntime::class, 'pointOf']),
        ];
    }
}
