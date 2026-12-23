<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * Which Polkurier services deliver to a recipient pickup point, and which map widget provider lists
 * their points (ADR-0008, decision 4).
 *
 * The Polkurier points map searches by provider (one of eight point networks), not by service code,
 * and several services share one provider: `INPOST_PACZKOMAT_ECONOMY` uses the `INPOST_PACZKOMAT`
 * points, `ORLEN_POINT_POINT` the `PACZKA_W_RUCHU` ones. The built-in table comes from the Polkurier
 * service code (status: verified), including the Pocztex Allegro variants missing from the widget's
 * own translation. Installations can extend it through `polkurier_sylius.additional_point_services`.
 *
 * A Sylius shipping method may be mapped only to a service for which providerForCarrier() returns a
 * provider. The shop derives the provider from this registry at read time, so it depends neither on
 * the catalog cache nor on an API call, and a corrected table applies to existing mappings at once.
 *
 * @internal
 */
final class PointServiceRegistry
{
    /** Provider ids understood by the Polkurier points map widget. */
    public const PROVIDERS = [
        'INPOST_PACZKOMAT',
        'POCZTEX_PUNKT',
        'PACZKA_W_RUCHU',
        'DPD_POINT',
        'FEDEX_DTR',
        'DHL_POINT',
        'UPS_AP_POINT_POINT',
        'INPOST_INTERNATIONAL',
    ];

    /** Services with `points_map.recipient_point = REQUIRED` and the provider listing their points. */
    public const DEFAULT_SERVICES = [
        'INPOST_PACZKOMAT' => 'INPOST_PACZKOMAT',
        'INPOST_PACZKOMAT_ALLEGRO' => 'INPOST_PACZKOMAT',
        'INPOST_PACZKOMAT_ECONOMY' => 'INPOST_PACZKOMAT',
        'INPOST_INTERNATIONAL' => 'INPOST_INTERNATIONAL',
        'PACZKA_W_RUCHU' => 'PACZKA_W_RUCHU',
        'ORLEN_POINT_POINT' => 'PACZKA_W_RUCHU',
        'POCZTEX_KURIER_PUNKT' => 'POCZTEX_PUNKT',
        'POCZTEX_KURIER_PUNKT_ALLEGRO' => 'POCZTEX_PUNKT',
        'POCZTEX_PUNKT_PUNKT' => 'POCZTEX_PUNKT',
        'POCZTEX_PUNKT_PUNKT_ALLEGRO' => 'POCZTEX_PUNKT',
        'DHL_POINT' => 'DHL_POINT',
        'DPD_POINT' => 'DPD_POINT',
        'DPD_COURIER_POINT' => 'DPD_POINT',
        'UPS_AP_COURIER_POINT' => 'UPS_AP_POINT_POINT',
        'UPS_AP_POINT_POINT' => 'UPS_AP_POINT_POINT',
        'FEDEX_DTR' => 'FEDEX_DTR',
    ];

    /**
     * Services that take a sender drop-off point (`points_map.sender_point` REQUIRED or OPTIONAL) and the
     * provider whose points the sender may use (ADR-0011 P10). Verified in the service code
     * (`MapCouriersServices::getPointsMap()`, the `CourierPoints*::getSupportedProviders()` classes,
     * 2026-11-22). A sender point of another provider is never sent.
     *
     * InPost International takes a domestic InPost drop-off point: its own points never accept parcels
     * (`send` is always false), and the service code sends InPost only the type of the sender's point
     * (corrected 2026-12-22, ADR-0037; service code and the test API).
     */
    public const SENDER_SERVICES = [
        'POCZTEX_PUNKT' => 'POCZTEX_PUNKT',
        'POCZTEX_PUNKT_ALLEGRO' => 'POCZTEX_PUNKT',
        'POCZTEX_PUNKT_PUNKT' => 'POCZTEX_PUNKT',
        'POCZTEX_PUNKT_PUNKT_ALLEGRO' => 'POCZTEX_PUNKT',
        'DPD_POINT_COURIER' => 'DPD_POINT',
        'DPD_POINT' => 'DPD_POINT',
        'UPS_AP_POINT_COURIER' => 'UPS_AP_POINT_POINT',
        'UPS_AP_POINT_POINT' => 'UPS_AP_POINT_POINT',
        'INPOST_PACZKOMAT' => 'INPOST_PACZKOMAT',
        'INPOST_PACZKOMAT_ALLEGRO' => 'INPOST_PACZKOMAT',
        'INPOST_PACZKOMAT_ECONOMY' => 'INPOST_PACZKOMAT',
        'INPOST_PACZKOMAT_KURIER' => 'INPOST_PACZKOMAT',
        'INPOST_INTERNATIONAL' => 'INPOST_PACZKOMAT',
    ];

    /**
     * Services whose draft orders no courier unless the merchant asks for one, although the carrier list reports
     * `nocourierorder.default: false` (owner's decision 2026-12-23, ADR-0011): InPost International works like the
     * domestic InPost point service, the merchant drops the parcel off.
     */
    public const NO_COURIER_BY_DEFAULT = ['INPOST_INTERNATIONAL'];

    /** @var array<string, string> */
    private readonly array $services;

    /**
     * @param iterable<string, string> $additionalServices service code => provider, from the installation
     *                                                     config; an entry overrides the built-in one
     *
     * @throws InvalidCarrierException when a service code has the wrong shape or the provider is unknown
     */
    public function __construct(iterable $additionalServices = [])
    {
        $services = self::DEFAULT_SERVICES;
        foreach ($additionalServices as $code => $provider) {
            $code = (string) $code;
            if (!Carrier::isValidCode($code) || !in_array($provider, self::PROVIDERS, true)) {
                throw InvalidCarrierException::forField('additional_point_services');
            }
            $services[$code] = $provider;
        }
        $this->services = $services;
    }

    /**
     * The widget provider for a service code, regardless of what any account's catalog says.
     *
     * Used where only the stored mapping is at hand (the shop); null means the service is unknown here
     * and a point cannot be chosen for it.
     */
    public function providerFor(string $serviceCode): ?string
    {
        return $this->services[$serviceCode] ?? null;
    }

    /**
     * The widget provider for a catalog entry that delivers to a recipient pickup point, or null when
     * the entry does not qualify as a point service.
     *
     * Both conditions must hold: the account's catalog reports a required recipient point (an absent
     * or unknown `points_map` does not count) and this registry knows the provider.
     */
    public function providerForCarrier(Carrier $carrier): ?string
    {
        if (PointRequirement::Required !== $carrier->getRecipientPoint()) {
            return null;
        }

        return $this->providerFor($carrier->getCode());
    }

    /**
     * Whether a mapped service needs a recipient pickup point at checkout (ADR-0011 P8, amending ADR-0008
     * decision 12): always when this registry knows a provider for it, even if the mapping was stored as a
     * courier service, and otherwise as stored. Fail-closed: a registry entry can only add the requirement.
     *
     * @param string $serviceCode          service code stored in the mapping
     * @param bool   $mappedAsPointService the `requires_point` flag derived when the mapping was saved
     */
    public function requiresPoint(string $serviceCode, bool $mappedAsPointService): bool
    {
        return $mappedAsPointService || null !== $this->providerFor($serviceCode);
    }

    /**
     * Whether a shipment draft of this service orders no courier until the merchant chooses otherwise, whatever default
     * the carrier list reports. Read when the draft is built, so it also applies to catalog snapshots already stored.
     */
    public function skipsCourierByDefault(string $serviceCode): bool
    {
        return in_array($serviceCode, self::NO_COURIER_BY_DEFAULT, true);
    }

    /**
     * Whether one account's catalog entry describes a courier service a shipping method may be mapped to
     * (ADR-0011 P8, P10): unknown to the recipient registry, explicitly no recipient point and a sender
     * point explicitly none or optional, or required when the plugin knows the provider of the sender's
     * drop-off points (senderProviderFor), so the channel sender can supply one. A required sender point
     * of an unknown provider, an absent or unknown `points_map`, or an unknown sender point does not
     * count (fail-closed).
     */
    public function isCourierService(Carrier $carrier): bool
    {
        if (null !== $this->providerFor($carrier->getCode()) || PointRequirement::None !== $carrier->getRecipientPoint()) {
            return false;
        }

        return match ($carrier->getSenderPoint()) {
            PointRequirement::None, PointRequirement::Optional => true,
            PointRequirement::Required => null !== $this->senderProviderFor($carrier->getCode()),
            default => false,
        };
    }

    /**
     * Whether the plugin can ship with one account's catalog entry (ADR-0011 P8, ADR-0014 W6-D5): a point service whose
     * provider this registry knows (providerForCarrier()) or a door-to-door courier service (isCourierService()).
     *
     * The single rule behind both the shipping method mapping form (MappableServices, per account) and the services the
     * admin may choose on a shipment draft (OfferedDraftServices, active account only), so the two lists cannot drift.
     */
    public function isSupportedService(Carrier $carrier): bool
    {
        return null !== $this->providerForCarrier($carrier) || $this->isCourierService($carrier);
    }

    /**
     * The provider of the sender drop-off points a service takes (P10), or null when the service takes
     * none known to the plugin; a sender point is then never sent for it.
     */
    public function senderProviderFor(string $serviceCode): ?string
    {
        return self::SENDER_SERVICES[$serviceCode] ?? null;
    }

    /**
     * Providers a channel sender's drop-off point may belong to, for the sender form (P10).
     *
     * @return list<string>
     */
    public function senderProviders(): array
    {
        return array_values(array_unique(self::SENDER_SERVICES));
    }

    /**
     * Every known point service with its provider: the built-in ones first, then the configured additions.
     *
     * @return array<string, string>
     */
    public function services(): array
    {
        return $this->services;
    }
}
