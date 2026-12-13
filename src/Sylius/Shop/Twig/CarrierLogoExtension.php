<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes the carrier brand of a shipping method to the shop checkout templates (ADR-0020), so the shipping
 * step and the checkout order summary can show the bundled carrier logo next to each Polkurier-mapped method. The lookup itself is lazy and
 * lives in CarrierLogoRuntime, which is only built when a template asks for a logo.
 *
 * @internal
 */
final class CarrierLogoExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_carrier_logo', [CarrierLogoRuntime::class, 'logoOf']),
        ];
    }
}
