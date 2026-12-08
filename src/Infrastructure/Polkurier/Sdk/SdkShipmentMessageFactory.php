<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Domain\Shipment\CashOnDelivery;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Polkurier\SyliusPlugin\Domain\Shipment\Parcel;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\Pickup as DomainPickup;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Polkurier\Webservice\Dto\Request\Order\CreateOrderMessage;
use Polkurier\Webservice\Entity\Order;
use Polkurier\Webservice\Entity\Order\Address;
use Polkurier\Webservice\Entity\Order\Cod;
use Polkurier\Webservice\Entity\Order\PackItem;
use Polkurier\Webservice\Entity\Order\Pickup;
use Polkurier\Webservice\Enum\Order\AdditionalServiceEnum;
use Polkurier\Webservice\Enum\Order\CodReturnTypeEnum;
use Polkurier\Webservice\Enum\Order\CodTypeEnum;
use Polkurier\Webservice\Enum\Order\PackTypeEnum;
use Polkurier\Webservice\Enum\Order\ShipmentTypeEnum;

/**
 * Maps a domain ShipmentRequest to the SDK's CreateOrderMessage, shared by valuation and, from R6, `create_order`.
 *
 * This is the only place that decides the wire form of a shipment (ADR-0011, decision 4):
 * - the street goes as separate `street`, `housenumber` and `flatnumber` keys (decision D2; how the
 *   service joins them is open question Q14);
 * - phones are reduced to digits and Polish postcodes to `NN-NNN` (WireFormat);
 * - weights go in kilograms, money in PLN;
 * - the description is cut to the wire limit on a character boundary;
 * - cash on delivery is sent only for a positive amount, with a validated Polish account number;
 * - the catalog flag `END_OF_WEEK_COLLECTION` becomes `WEEK_COLLECTION`, which `create_order` reads;
 * - carrier-specific `additional_fields` go out as given (names and values were checked by the validator);
 * - `external_*` identifiers are never set here: they belong to the submission use case (R6).
 * - `platform` (`pl.polkurier.sylius`) goes only with `create_order`, through createForSubmission() and
 *   PlatformTaggedOrder; valuation sends the plain SDK order.
 *
 * The request is expected to have passed ShipmentRequestValidator. A value the wire cannot carry is
 * still refused here, before anything is sent, with an exception naming only the field.
 *
 * @internal
 */
final class SdkShipmentMessageFactory
{
    /** Additional-service names that differ between `available_carriers` and `create_order`. */
    private const SERVICE_ALIASES = ['END_OF_WEEK_COLLECTION' => AdditionalServiceEnum::WeekendDelivery];

    private const COD_CURRENCY = 'PLN';

    /**
     * Builds the SDK message for one shipment request.
     *
     * @param ShipmentRequest $request a request free of validator errors
     *
     * @return CreateOrderMessage the payload `order_valuation_v2` and `create_order` take
     *
     * @throws InvalidShipmentRequestException when a value cannot be put on the wire (phone, postcode, COD, service flag)
     */
    public function create(ShipmentRequest $request): CreateOrderMessage
    {
        return $this->build($request, Order::class);
    }

    /**
     * Builds the `create_order` message: the same order as create(), tagged with the plugin's `platform`.
     *
     * @param ShipmentRequest $request a request free of validator errors
     *
     * @return CreateOrderMessage the payload `create_order` takes, its order a PlatformTaggedOrder
     *
     * @throws InvalidShipmentRequestException when a value cannot be put on the wire (phone, postcode, COD, service flag)
     */
    public function createForSubmission(ShipmentRequest $request): CreateOrderMessage
    {
        return $this->build($request, PlatformTaggedOrder::class);
    }

    /**
     * @param class-string<Order> $orderClass the SDK order or a subclass adding fields of its own
     */
    private function build(ShipmentRequest $request, string $orderClass): CreateOrderMessage
    {
        $order = new $orderClass(
            courier: $request->getServiceCode(),
            shipmentType: ShipmentTypeEnum::from($request->getShipmentType()->value),
            packs: array_map(self::pack(...), $request->getParcels()),
            sender: self::address($request->getSender(), 'sender'),
            recipient: self::address($request->getRecipient(), 'recipient'),
            cod: self::cod($request->getCashOnDelivery()),
            insurance: self::insurance($request->getInsuranceMinor()),
            courierService: self::services($request->getAdditionalServices()),
            additionalFields: $request->getAdditionalFields(),
            description: WireFormat::fitDescription($request->getDescription()),
            pickup: self::pickup($request->getPickup()),
            coverAddress: self::coverAddress($request->getCoverAddress()),
        );

        return new CreateOrderMessage($order);
    }

    /**
     * `cover_address` block (the address printed on the label instead of the sender's): absent without one.
     *
     * The SDK quirk normalizer trims the block to the keys the service reads and renames `flatnumber`, so the
     * country and point the shared mapper sets never reach the wire.
     */
    private static function coverAddress(?Party $party): ?Address
    {
        return null === $party ? null : self::address($party, 'cover_address');
    }

    /**
     * `pickup` block: absent without a choice, `nocourierorder` alone when the sender hands the parcel over,
     * otherwise the date and, when both ends are known, the window (Europe/Warsaw wall-clock, as offered).
     */
    private static function pickup(?DomainPickup $pickup): ?Pickup
    {
        if (null === $pickup) {
            return null;
        }
        if ($pickup->noCourierOrder) {
            return new Pickup(noCourierOrder: true);
        }

        if (!$pickup->hasDate()) {
            return null;
        }

        $zone = new \DateTimeZone('Europe/Warsaw');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $pickup->date, $zone);
        // createFromFormat() rolls 2026-13-45 over to a real day; a date that does not read back as given is malformed.
        if (false === $date || $date->format('Y-m-d') !== $pickup->date) {
            throw InvalidShipmentRequestException::forField('pickup.pickupdate');
        }
        if (!$pickup->hasHours()) {
            return new Pickup($date);
        }

        $from = \DateTimeImmutable::createFromFormat('!H:i', (string) $pickup->timeFrom, $zone);
        $to = \DateTimeImmutable::createFromFormat('!H:i', (string) $pickup->timeTo, $zone);
        if (false === $from || false === $to) {
            throw InvalidShipmentRequestException::forField('pickup.pickuptimefrom');
        }

        return new Pickup($date, $from, $to);
    }

    private static function pack(Parcel $parcel): PackItem
    {
        return new PackItem(
            $parcel->getLengthCm(),
            $parcel->getWidthCm(),
            $parcel->getHeightCm(),
            $parcel->getWeightKg(),
            PackTypeEnum::from($parcel->getType()->value),
            $parcel->getAmount(),
        );
    }

    private static function address(Party $party, string $field): Address
    {
        $country = $party->getCountryCode();
        $phone = WireFormat::phoneDigits($party->getPhone(), $country)
            ?? throw InvalidShipmentRequestException::forField($field . '.phone');

        $postcode = trim($party->getPostcode());
        if ('PL' === $country && '' !== $postcode) {
            $postcode = WireFormat::polishPostcode($postcode)
                ?? throw InvalidShipmentRequestException::forField($field . '.postcode');
        }

        $street = $party->getAddress();

        return new Address(
            person: $party->getPerson(),
            street: $street->getStreet(),
            city: $party->getCity(),
            postcode: $postcode,
            email: self::optional($party->getEmail()),
            phone: $phone,
            company: self::optional($party->getCompany()),
            houseNumber: self::optional($street->getHouseNumber()),
            flatNumber: self::optional($street->getFlatNumber()),
            country: $country,
            pointId: self::optional($party->getPointId() ?? ''),
        );
    }

    private static function cod(?CashOnDelivery $cod): ?Cod
    {
        // The service silently ignores a zero amount (docs/reference/polkurier-api-r5-answers.md §2);
        // sending no block at all says the same thing without relying on that.
        if (null === $cod || $cod->getAmountMinor() <= 0) {
            return null;
        }
        if (self::COD_CURRENCY !== $cod->getCurrency()) {
            throw InvalidShipmentRequestException::forField('COD.currency');
        }

        $account = '';
        if ($cod->getReturn()->requiresBankAccount()) {
            $account = WireFormat::polishBankAccount($cod->getBankAccount() ?? '')
                ?? throw InvalidShipmentRequestException::forField('COD.codbankaccount');
        }

        return new Cod(
            self::toPln($cod->getAmountMinor()),
            $account,
            CodTypeEnum::from($cod->getSettlement()->value),
            CodReturnTypeEnum::from($cod->getReturn()->value),
        );
    }

    private static function insurance(?int $insuranceMinor): ?float
    {
        return null === $insuranceMinor || $insuranceMinor <= 0 ? null : self::toPln($insuranceMinor);
    }

    /**
     * @param list<string> $services
     *
     * @return list<AdditionalServiceEnum>
     */
    private static function services(array $services): array
    {
        $mapped = [];
        foreach ($services as $service) {
            $case = self::SERVICE_ALIASES[$service] ?? AdditionalServiceEnum::tryFrom($service)
                ?? throw InvalidShipmentRequestException::forField('courierservice');
            if (!in_array($case, $mapped, true)) {
                $mapped[] = $case;
            }
        }

        return $mapped;
    }

    private static function toPln(int $minor): float
    {
        return round($minor / 100, 2);
    }

    private static function optional(string $value): ?string
    {
        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
