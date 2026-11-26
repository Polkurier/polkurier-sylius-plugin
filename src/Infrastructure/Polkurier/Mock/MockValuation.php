<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\Result\ServiceQuote;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationListResult;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationResult;
use Polkurier\SyliusPlugin\Application\Port\Valuation;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * Valuation of the default `mock` transport: a deterministic price list, without any network traffic.
 *
 * Every parcel row is priced at a base amount plus a surcharge per started kilogram, multiplied by the
 * row's piece count; the rows are summed, gross with 23% VAT. A row above MAX_PARCEL_GRAMS gives
 * ValuationOutcome::CannotCarry, so the draft screen can show both answers on a fresh installation. Results are flagged `simulated`
 * and do not depend on the profile, because the mock has no accounts.
 *
 * quoteAll() prices every service of MockCarrierCatalog (skipping those the request cannot use: cash on delivery
 * on a service without it); a parcel above MAX_PARCEL_GRAMS gives an empty list. Services differ by a fixed surcharge
 * (SERVICE_SURCHARGE_NET_MINOR) so the rows are not identical; DPD and the services the Behat features price have none.
 *
 * @internal
 */
final class MockValuation implements Valuation
{
    public const BASE_NET_MINOR = 1500;

    public const PER_KG_NET_MINOR = 50;

    public const MAX_PARCEL_GRAMS = 30_000;

    /**
     * Net surcharge per shipment by service code, in grosze; a service not listed has none. DPD, INPOST_PACZKOMAT and
     * DPD_POINT, the services existing tests and Behat scenarios price, stay at the base price.
     */
    public const SERVICE_SURCHARGE_NET_MINOR = [
        'POCZTEX_PUNKT' => 200,
        'UPS' => 400,
        'RABEN' => 1500,
    ];

    private readonly MockCarrierCatalog $catalog;

    public function __construct()
    {
        $this->catalog = new MockCarrierCatalog();
    }

    public function quote(ApiProfile $profile, ShipmentRequest $request): ValuationResult
    {
        foreach ($request->getParcels() as $parcel) {
            if ($parcel->getWeightGrams() > self::MAX_PARCEL_GRAMS) {
                return new ValuationResult($request->getServiceCode(), ValuationOutcome::CannotCarry, simulated: true);
            }
        }
        $net = self::netMinor($request);

        return new ValuationResult(
            $request->getServiceCode(),
            ValuationOutcome::Priced,
            $net,
            (int) round($net * 1.23),
            simulated: true,
        );
    }

    public function quoteAll(ApiProfile $profile, ShipmentRequest $request): ValuationListResult
    {
        foreach ($request->getParcels() as $parcel) {
            if ($parcel->getWeightGrams() > self::MAX_PARCEL_GRAMS) {
                return new ValuationListResult([], simulated: true);
            }
        }

        $quotes = [];
        foreach ($this->catalog->listCarriers($profile)->getCarriers() as $carrier) {
            if (null !== $request->getCashOnDelivery() && false === $carrier->getCapabilities()->cashOnDelivery) {
                continue;
            }
            $net = self::netMinorFor($request, $carrier->getCode());
            $quotes[] = new ServiceQuote($carrier->getCode(), $carrier->getName(), ValuationOutcome::Priced, $net, (int) round($net * 1.23));
        }

        return new ValuationListResult($quotes, simulated: true);
    }

    /**
     * Simulated net price of the request in grosze, shared with MockOrderSubmission so that the simulated order costs
     * what the simulated valuation said (ADR-0014 W5-D9): every parcel row costs its piece count times the base amount
     * plus the surcharge per started kilogram of one piece.
     *
     * @param ShipmentRequest $request request to price; the weight limit is not checked here
     */
    public static function netMinor(ShipmentRequest $request): int
    {
        return self::netMinorFor($request, $request->getServiceCode());
    }

    /**
     * Simulated net price of the request's parcels for the given service: the shared rule behind quote(), quoteAll()
     * and the simulated order, so a list row costs what a single quote for that service would.
     *
     * @param ShipmentRequest $request     request whose parcels are priced; its own service code is ignored
     * @param string          $serviceCode service to price, which adds its SERVICE_SURCHARGE_NET_MINOR once per shipment
     */
    public static function netMinorFor(ShipmentRequest $request, string $serviceCode): int
    {
        $net = self::SERVICE_SURCHARGE_NET_MINOR[$serviceCode] ?? 0;
        foreach ($request->getParcels() as $parcel) {
            $net += $parcel->getAmount() * (self::BASE_NET_MINOR + self::PER_KG_NET_MINOR * (int) ceil($parcel->getWeightGrams() / 1000));
        }

        return $net;
    }
}
