<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\RuntimeExtensionInterface;

/**
 * Twig runtime behind AdminPointsMapExtension: exposes the `polkurier_sylius.admin_points_map.enabled` switch to
 * admin templates (ADR-0012 P6, ADR-0037 N7).
 *
 * Sylius admin adapter. The components of the draft and sender cards enforce the switch on the server before a map
 * token is issued; this runtime only lets templates leave the static driver out when the map is off.
 *
 * @internal
 */
final class AdminPointsMapRuntime implements RuntimeExtensionInterface
{
    public function __construct(private readonly bool $enabled)
    {
    }

    /**
     * Whether the admin points map is switched on in the plugin configuration.
     *
     * @return bool true when "choose on the map" is offered in the admin, false by default
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
