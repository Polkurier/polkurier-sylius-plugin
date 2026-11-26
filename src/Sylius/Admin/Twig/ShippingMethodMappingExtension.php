<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig functions of the shipping method mapping pages, the carrier list card of the channel settings
 * and the credentials warning on the Sylius shipping method pages; the work is done lazily by
 * ShippingMethodMappingRuntime and CredentialWarningRuntime, so registering the extension costs no
 * database or cache access.
 *
 * @internal
 */
final class ShippingMethodMappingExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_sylius_mapping_status', [ShippingMethodMappingRuntime::class, 'status']),
            new TwigFunction('polkurier_sylius_mapping_is_detached', [ShippingMethodMappingRuntime::class, 'isDetached']),
            new TwigFunction('polkurier_sylius_mapping_service_code_shown', [ShippingMethodMappingRuntime::class, 'serviceCodeShown']),
            new TwigFunction('polkurier_sylius_carrier_catalog_summaries', [ShippingMethodMappingRuntime::class, 'catalogSummaries']),
            new TwigFunction('polkurier_sylius_credential_gaps', [CredentialWarningRuntime::class, 'forShippingMethods']),
            new TwigFunction('polkurier_sylius_shipping_method_credential_gaps', [CredentialWarningRuntime::class, 'forShippingMethod']),
            new TwigFunction('polkurier_sylius_mapping_lacks_credentials', [CredentialWarningRuntime::class, 'lacksCredentials']),
        ];
    }
}
