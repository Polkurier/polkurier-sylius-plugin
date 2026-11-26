<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * Polkurier service mapped to a Sylius shipping method in a channel (ADR-0008), as returned by
 * ShippingConfiguration.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ConfiguredService
{
    /**
     * @param string $code          service code sent as `courier`
     * @param string $name          display name stored with the mapping
     * @param bool   $requiresPoint whether the mapping was saved as a pickup point service (`requires_point`,
     *                              ADR-0011 P8); true by default, the fail-closed reading of older rows
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly bool $requiresPoint = true,
    ) {
    }
}
