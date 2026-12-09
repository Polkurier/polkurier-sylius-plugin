<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * Carrier brand whose bundled logo the shop shows next to a shipping method (ADR-0020).
 *
 * The Polkurier API returns no brand field, only a service code, and codes cannot be grouped by prefix:
 * `CODE_UPS_FOREIGN_*` belongs to UPS and `DPDEXP` to DPD, while `PACZKA_W_RUCHU` and `ORLEN_POINT_POINT` share
 * no prefix at all. The mapping is therefore an exact, case-sensitive table, taken from the service codes of
 * Polkurier's `MapCouriers::COURIERS_API_MAP_LIST`. Services without a recognisable public brand (AMBRO*,
 * INDIVIDUAL_PRICING), numeric codes and unknown codes deliberately have no logo.
 *
 * The backing value is the file name of the logo (`public/carrier-logos/<value>.svg`). Used by the shop Twig
 * `CarrierLogoRuntime`; it depends on nothing outside the Domain layer.
 *
 * @internal
 */
enum CarrierBrand: string
{
    case Dpd = 'dpd';
    case Dhl = 'dhl';
    case Ups = 'ups';
    case Fedex = 'fedex';
    case Gls = 'gls';
    case Inpost = 'inpost';
    case Pocztex = 'pocztex';
    case OrlenPaczka = 'orlen-paczka';
    case Geis = 'geis';
    case Raben = 'raben';
    case Suus = 'suus';

    /** Polkurier service code => brand. */
    private const array SERVICE_BRANDS = [
        'DPD' => self::Dpd,
        'DPDEXP' => self::Dpd,
        'DPD_9' => self::Dpd,
        'DPD_12' => self::Dpd,
        'DPD_ALLEGRO' => self::Dpd,
        'DPD_POINT' => self::Dpd,
        'DPD_COURIER_POINT' => self::Dpd,
        'DPD_POINT_COURIER' => self::Dpd,

        'DHL' => self::Dhl,
        'DHL_9' => self::Dhl,
        'DHL_12' => self::Dhl,
        'DHL_POINT' => self::Dhl,

        'UPS' => self::Ups,
        'UPS_ES' => self::Ups,
        'UPS_E' => self::Ups,
        'UPS_EP' => self::Ups,
        'UPS_EX' => self::Ups,
        'CODE_UPS_FOREIGN_EXPRESS_SAVER' => self::Ups,
        'CODE_UPS_FOREIGN_EXPRESS' => self::Ups,
        'CODE_UPS_FOREIGN_EXPEDITED' => self::Ups,
        'CODE_UPS_FOREIGN_STD_MULTI' => self::Ups,
        'UPS_AP_POINT_COURIER' => self::Ups,
        'UPS_AP_POINT_POINT' => self::Ups,
        'UPS_AP_COURIER_POINT' => self::Ups,

        'FEDEX' => self::Fedex,
        'FEDEX_IE' => self::Fedex,
        'FEDEX_DTR' => self::Fedex,

        'GLS_FOREIGN' => self::Gls,
        'GLS_DOMESTIC' => self::Gls,

        'INPOST' => self::Inpost,
        'INPOST_PACZKOMAT' => self::Inpost,
        'INPOST_PACZKOMAT_ALLEGRO' => self::Inpost,
        'INPOST_PACZKOMAT_KURIER' => self::Inpost,
        'INPOST_PACZKOMAT_ECONOMY' => self::Inpost,
        'INPOST_INTERNATIONAL' => self::Inpost,

        'POCZTEX_KURIER' => self::Pocztex,
        'POCZTEX_PUNKT' => self::Pocztex,
        'POCZTEX_PUNKT_PUNKT' => self::Pocztex,
        'POCZTEX_KURIER_PUNKT' => self::Pocztex,
        'POCZTEX_KURIER_ALLEGRO' => self::Pocztex,
        'POCZTEX_PUNKT_ALLEGRO' => self::Pocztex,
        'POCZTEX_PUNKT_PUNKT_ALLEGRO' => self::Pocztex,
        'POCZTEX_KURIER_PUNKT_ALLEGRO' => self::Pocztex,
        'POCZTEX_PALETTE' => self::Pocztex,

        'PACZKA_W_RUCHU' => self::OrlenPaczka,
        'ORLEN_POINT_POINT' => self::OrlenPaczka,

        'GEIS' => self::Geis,
        'ETL' => self::Geis,

        'RABEN' => self::Raben,
        'RABEN_EXPORT' => self::Raben,
        'RABEN_IMPORT' => self::Raben,

        'SUUS' => self::Suus,
    ];

    /**
     * Resolves the brand of a Polkurier service code.
     *
     * @param string $serviceCode Polkurier service code, matched exactly and case-sensitively
     *
     * @return self|null the brand, or null when the code has no bundled logo (unknown, numeric, AMBRO*, ...)
     */
    public static function forServiceCode(string $serviceCode): ?self
    {
        return self::SERVICE_BRANDS[$serviceCode] ?? null;
    }

    /**
     * Brand proper name, used as the alternative text of the logo.
     */
    public function label(): string
    {
        return match ($this) {
            self::Dpd => 'DPD',
            self::Dhl => 'DHL',
            self::Ups => 'UPS',
            self::Fedex => 'FedEx',
            self::Gls => 'GLS',
            self::Inpost => 'InPost',
            self::Pocztex => 'Pocztex',
            self::OrlenPaczka => 'ORLEN Paczka',
            self::Geis => 'Geis',
            self::Raben => 'Raben',
            self::Suus => 'Suus',
        };
    }
}
