<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;

/**
 * Short summary of the request one bulk row would send (ADR-0028 K5): service, recipient city and country only,
 * parcels, cash on delivery, insurance and the pickup choice.
 *
 * Built by BulkReviewBuilder from the draft, rendered by the bulk page. Deliberately carries no recipient name,
 * street, phone or e-mail: the bulk page lists many orders at once and the admin opens the draft for the details.
 *
 * @internal
 */
final readonly class BulkRequestSummary
{
    public const PICKUP_NONE = 'none';

    public const PICKUP_NO_COURIER = 'no_courier';

    public const PICKUP_DATE = 'date';

    /**
     * @param string      $serviceCode    Polkurier service code
     * @param string|null $serviceName    name of the service, when the catalog knows it
     * @param string      $city           recipient city
     * @param string      $countryCode    recipient country code
     * @param bool        $usesPoint      the recipient gets the parcel at a pickup point
     * @param int         $parcelCount    parcels in the request (amounts summed)
     * @param int         $weightGrams    total weight of the parcels
     * @param int|null    $codMinor       cash on delivery amount, null without
     * @param string|null $codCurrency    currency of the cash on delivery
     * @param int|null    $insuranceMinor insurance amount in PLN minor units, null without
     * @param string      $pickup         PICKUP_NONE, PICKUP_NO_COURIER or PICKUP_DATE
     * @param string|null $pickupDate     chosen pickup day (Y-m-d), PICKUP_DATE only
     * @param string|null $pickupFrom     start of the chosen window, when it has hours
     * @param string|null $pickupTo       end of the chosen window, when it has hours
     */
    public function __construct(
        public string $serviceCode,
        public ?string $serviceName,
        public string $city,
        public string $countryCode,
        public bool $usesPoint,
        public int $parcelCount,
        public int $weightGrams,
        public ?int $codMinor,
        public ?string $codCurrency,
        public ?int $insuranceMinor,
        public string $pickup,
        public ?string $pickupDate = null,
        public ?string $pickupFrom = null,
        public ?string $pickupTo = null,
    ) {
    }

    /**
     * The summary of a draft's request.
     *
     * @param ShipmentDraft $draft draft built for the row
     */
    public static function of(ShipmentDraft $draft): self
    {
        $request = $draft->request;
        $recipient = $request->getRecipient();
        $parcels = 0;
        $grams = 0;
        foreach ($request->getParcels() as $parcel) {
            $parcels += $parcel->getAmount();
            $grams += $parcel->getWeightGrams() * $parcel->getAmount();
        }
        $cod = $request->getCashOnDelivery();
        $pickup = $request->getPickup();
        $mode = match (true) {
            null === $pickup => self::PICKUP_NONE,
            $pickup->noCourierOrder => self::PICKUP_NO_COURIER,
            $pickup->hasDate() => self::PICKUP_DATE,
            default => self::PICKUP_NONE,
        };

        return new self(
            $request->getServiceCode(),
            $draft->serviceName,
            $recipient->getCity(),
            $recipient->getCountryCode(),
            $recipient->usesPoint(),
            $parcels,
            $grams,
            $cod?->getAmountMinor(),
            $cod?->getCurrency(),
            $request->getInsuranceMinor(),
            $mode,
            self::PICKUP_DATE === $mode ? $pickup?->date : null,
            self::PICKUP_DATE === $mode && true === $pickup?->hasHours() ? $pickup->timeFrom : null,
            self::PICKUP_DATE === $mode && true === $pickup?->hasHours() ? $pickup->timeTo : null,
        );
    }
}
