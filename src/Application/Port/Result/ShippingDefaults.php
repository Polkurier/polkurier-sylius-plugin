<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Domain\Shipment\WeightUnit;

/**
 * Shipping defaults of a channel (ADR-0011 D5, D12, slice P9), as returned by
 * ShippingConfiguration::shippingDefaults().
 *
 * Never absent: a channel without stored defaults gets builtIn(), the values the draft used before
 * P9, so existing installations behave as before.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class ShippingDefaults
{
    /**
     * @param WeightUnit           $weightUnit           unit of the Sylius variant weights
     * @param string               $descriptionTemplate  contents description template with `{number}`
     * @param InsuranceDefaultMode $insuranceMode        how drafts without an insurance override are insured
     * @param int|null             $insuranceAmountMinor fixed declared value in grosze; positive, only with the fixed mode
     * @param int|null             $defaultCoverAddressId label address template the drafts inherit (P11a); null = none,
     *                                                    the paid service is never ordered without the admin choosing it
     * @param list<AdditionalService> $defaultServices    services the drafts inherit (P13 S2); only channel default candidates
     *                                                    (D3), empty after installation
     * @param CodSettlement           $codSettlement      cash on delivery settlement term the drafts inherit (ADR-0014 W4c)
     * @param CodReturn               $codReturn          cash on delivery return method the drafts inherit (ADR-0014 W4c)
     */
    public function __construct(
        public readonly WeightUnit $weightUnit,
        public readonly string $descriptionTemplate,
        public readonly InsuranceDefaultMode $insuranceMode,
        public readonly ?int $insuranceAmountMinor = null,
        public readonly ?int $defaultCoverAddressId = null,
        public readonly array $defaultServices = [],
        public readonly CodSettlement $codSettlement = CodSettlement::DEFAULT,
        public readonly CodReturn $codReturn = CodReturn::DEFAULT,
    ) {
        foreach ($defaultServices as $service) {
            if (!$service instanceof AdditionalService || !$service->isChannelDefaultCandidate()) {
                throw new \InvalidArgumentException('A channel default service must be a channel default candidate.');
            }
        }
    }

    /** Kilograms, the built-in description template, no insurance, no label address, no additional services, COD S/BA. */
    public static function builtIn(): self
    {
        return new self(WeightUnit::Kilogram, DescriptionTemplate::DEFAULT, InsuranceDefaultMode::None);
    }
}
