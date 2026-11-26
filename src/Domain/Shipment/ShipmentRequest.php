<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * What the plugin intends to send to Polkurier for one Sylius shipment (ADR-0011, decision 2).
 *
 * The common input of `order_valuation_v2` and, from R6, `create_order`; built from the order and the
 * channel's shipping configuration, checked by ShipmentRequestValidator and turned into the SDK
 * message by the request mapper. It carries no `external_*` identifiers — those belong to a single
 * submission attempt, not to the draft. Immutable; holds personal data, so it masks dumps and refuses
 * serialization.
 *
 * @internal
 */
final class ShipmentRequest
{
    /** @var list<Parcel> */
    private readonly array $parcels;

    /** @var list<string> */
    private readonly array $additionalServices;

    /** @var array<string, string> */
    private readonly array $additionalFields;

    /**
     * @param string               $serviceCode        Polkurier service code (`courier`) from `available_carriers`
     * @param ShipmentType         $shipmentType       kind of consignment
     * @param string               $description        content description as it will be sent
     * @param Party                $sender             sender block
     * @param Party                $recipient          recipient block, with a point id for point services
     * @param array<mixed>         $parcels            list of Parcel, at least one for a valid request
     * @param CashOnDelivery|null  $cashOnDelivery     cash on delivery, null when the order has none
     * @param int|null             $insuranceMinor     declared value in grosze, null when not insured
     * @param array<mixed>         $additionalServices list of ADDITIONAL_SERVICE codes to enable
     * @param Pickup|null          $pickup             courier pickup (ADR-0011 P10); null sends no `pickup` block
     * @param Party|null           $coverAddress       address printed on the label instead of the sender's (`cover_address`,
     *                                                 P11a); orders the paid `COVER_ADDRESS_SENDER` service; null sends no block
     * @param array<mixed>         $additionalFields   carrier-specific `additional_fields`, field name => value (P13)
     *
     * @throws InvalidShipmentRequestException when $parcels, $additionalServices or $additionalFields hold wrong types
     */
    public function __construct(
        private readonly string $serviceCode,
        private readonly ShipmentType $shipmentType,
        private readonly string $description,
        private readonly Party $sender,
        private readonly Party $recipient,
        array $parcels,
        private readonly ?CashOnDelivery $cashOnDelivery = null,
        private readonly ?int $insuranceMinor = null,
        array $additionalServices = [],
        private readonly ?Pickup $pickup = null,
        private readonly ?Party $coverAddress = null,
        array $additionalFields = [],
    ) {
        $this->parcels = self::parcelList($parcels);
        $this->additionalServices = self::serviceList($additionalServices);
        $this->additionalFields = self::fieldMap($additionalFields);
    }

    public function getServiceCode(): string
    {
        return $this->serviceCode;
    }

    public function getShipmentType(): ShipmentType
    {
        return $this->shipmentType;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getSender(): Party
    {
        return $this->sender;
    }

    public function getRecipient(): Party
    {
        return $this->recipient;
    }

    /**
     * @return list<Parcel>
     */
    public function getParcels(): array
    {
        return $this->parcels;
    }

    public function getCashOnDelivery(): ?CashOnDelivery
    {
        return $this->cashOnDelivery;
    }

    public function getInsuranceMinor(): ?int
    {
        return $this->insuranceMinor;
    }

    /**
     * @return list<string>
     */
    public function getAdditionalServices(): array
    {
        return $this->additionalServices;
    }

    public function getPickup(): ?Pickup
    {
        return $this->pickup;
    }

    public function getCoverAddress(): ?Party
    {
        return $this->coverAddress;
    }

    /**
     * @return array<string, string>
     */
    public function getAdditionalFields(): array
    {
        return $this->additionalFields;
    }

    /**
     * Copy of the request with another pickup; the draft decides the pickup after the rest of the request.
     */
    public function withPickup(?Pickup $pickup): self
    {
        return new self(
            $this->serviceCode,
            $this->shipmentType,
            $this->description,
            $this->sender,
            $this->recipient,
            $this->parcels,
            $this->cashOnDelivery,
            $this->insuranceMinor,
            $this->additionalServices,
            $pickup,
            $this->coverAddress,
            $this->additionalFields,
        );
    }

    /**
     * Copy of the request for pricing another service (ADR-0014 W6-D7): the parcels, cash on delivery, insurance,
     * additional services, label address and recipient (with its point) stay, while the carrier fields and the pickup
     * are dropped, because both describe the current service only and another service would reject or misread them.
     *
     * @param string $serviceCode service to price the shipment with
     */
    public function forComparison(string $serviceCode): self
    {
        return new self(
            $serviceCode,
            $this->shipmentType,
            $this->description,
            $this->sender,
            $this->recipient,
            $this->parcels,
            $this->cashOnDelivery,
            $this->insuranceMinor,
            $this->additionalServices,
            null,
            $this->coverAddress,
            [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'serviceCode' => $this->serviceCode,
            'shipmentType' => $this->shipmentType->value,
            'description' => '***',
            'sender' => $this->sender,
            'recipient' => $this->recipient,
            'parcels' => count($this->parcels),
            'cashOnDelivery' => $this->cashOnDelivery,
            'insuranceMinor' => $this->insuranceMinor,
            'additionalServices' => $this->additionalServices,
            'pickup' => $this->pickup,
            'coverAddress' => $this->coverAddress,
            'additionalFields' => array_keys($this->additionalFields),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Shipment requests carry personal data and must not be serialized.');
    }

    /**
     * @param array<mixed> $parcels
     *
     * @return list<Parcel>
     */
    private static function parcelList(array $parcels): array
    {
        if (!array_is_list($parcels)) {
            throw InvalidShipmentRequestException::forField('packs');
        }

        $list = [];
        foreach ($parcels as $parcel) {
            if (!$parcel instanceof Parcel) {
                throw InvalidShipmentRequestException::forField('packs');
            }
            $list[] = $parcel;
        }

        return $list;
    }

    /**
     * @param array<mixed> $services
     *
     * @return list<string>
     */
    private static function serviceList(array $services): array
    {
        if (!array_is_list($services)) {
            throw InvalidShipmentRequestException::forField('courierservice');
        }

        $list = [];
        foreach ($services as $service) {
            if (!is_string($service)) {
                throw InvalidShipmentRequestException::forField('courierservice');
            }
            $list[] = $service;
        }

        return $list;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return array<string, string>
     */
    private static function fieldMap(array $fields): array
    {
        $map = [];
        foreach ($fields as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw InvalidShipmentRequestException::forField('additional_fields');
            }
            $map[$name] = $value;
        }

        return $map;
    }
}
