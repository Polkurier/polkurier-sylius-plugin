<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function `polkurier_sylius_admin_points_map_enabled()` of the admin pages that carry the points map driver
 * (ADR-0037 N2): the sender page loads the static driver only when the admin map is switched on, so a shop that keeps
 * the default (off, audit SEC-22) serves no map code at all there. The value comes from AdminPointsMapRuntime.
 *
 * @internal
 */
final class AdminPointsMapExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('polkurier_sylius_admin_points_map_enabled', [AdminPointsMapRuntime::class, 'isEnabled'])];
    }
}
