<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Query;

use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;

/**
 * What `get_courier_pickup_time` is asked for (ADR-0011 P10): the service, the shipment type and the
 * postcodes the service keys its pickup calendar on. Built from a shipment draft; also the local cache
 * key of the answer, so equal queries must compare equal field by field. Postcodes are not personal data
 * on their own, but they are never logged (only hashed into cache keys).
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class PickupWindowQuery
{
    /**
     * @param string       $serviceCode       Polkurier service code (`courier`)
     * @param string       $senderPostcode    sender postcode (`shipfrom`), as sent in the request
     * @param string|null  $recipientPostcode recipient postcode (`shipto`); null when unknown
     * @param ShipmentType $shipmentType      shipment type (`parcel`)
     * @param string       $recipientCountry  recipient ISO 3166-1 alpha-2 country; `shipto` is sent only for `PL`
     */
    public function __construct(
        public readonly string $serviceCode,
        public readonly string $senderPostcode,
        public readonly ?string $recipientPostcode,
        public readonly ShipmentType $shipmentType,
        public readonly string $recipientCountry = 'PL',
    ) {
    }

    /** The query for a draft's request: its service, type, sender postcode, recipient postcode and recipient country. */
    public static function fromRequest(ShipmentRequest $request): self
    {
        $recipientPostcode = $request->getRecipient()->getPostcode();

        return new self(
            $request->getServiceCode(),
            $request->getSender()->getPostcode(),
            '' !== $recipientPostcode ? $recipientPostcode : null,
            $request->getShipmentType(),
            $request->getRecipient()->getCountryCode(),
        );
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['serviceCode' => $this->serviceCode, 'shipmentType' => $this->shipmentType->value, 'postcodes' => '***'];
    }
}
