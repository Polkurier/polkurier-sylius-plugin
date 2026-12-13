<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Order data a shipment draft is built from, extracted from one Sylius shipment by the admin
 * adapter so that PrepareShipmentDraft does not depend on Sylius models.
 *
 * Holds the recipient's personal data: never logged; __debugInfo masks it.
 *
 * @internal
 */
final class DraftSource
{
    /**
     * @param int         $shipmentId         Sylius shipment id
     * @param string      $channelCode        channel of the order
     * @param string      $orderNumber        order number, used in the description
     * @param string      $orderState         Sylius order state (`new` or `fulfilled`, ADR-0014 D1)
     * @param string      $shipmentState      Sylius shipment state (`ready` or `shipped`, ADR-0014 D1)
     * @param string      $paymentState       Sylius order payment state
     * @param string|null $shippingMethodCode code of the shipment's shipping method
     * @param string      $firstName          shipping address first name
     * @param string      $lastName           shipping address last name
     * @param string      $company            shipping address company
     * @param string      $street             shipping address street line (one field in Sylius)
     * @param string      $postcode           shipping address postcode
     * @param string      $city               shipping address city
     * @param string      $countryCode        shipping address country, ISO 3166-1 alpha-2
     * @param string      $phone              shipping address phone, else the customer's phone
     * @param string      $email              customer e-mail
     * @param int         $orderTotalMinor    order total in minor units of $currencyCode (D6: the COD amount)
     * @param string      $currencyCode       order currency, ISO 4217
     * @param string|null $paymentMethodCode  code of the method of the order's last payment, any state
     * @param int         $shipmentCount      number of shipments of the order (COD taken once per order)
     * @param bool        $hasTracking        whether the Sylius shipment already has a tracking code (the value itself is not carried)
     * @param int         $otherLiveOrders    live Polkurier orders of this shipment besides its slot, i.e. detached orders
     *                                        (ADR-0024; unreadable ones included): above zero the order total is not
     *                                        taken as cash on delivery or insurance
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly string $channelCode,
        public readonly string $orderNumber,
        public readonly string $orderState,
        public readonly string $shipmentState,
        public readonly string $paymentState,
        public readonly ?string $shippingMethodCode,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly string $company,
        public readonly string $street,
        public readonly string $postcode,
        public readonly string $city,
        public readonly string $countryCode,
        public readonly string $phone,
        public readonly string $email,
        public readonly int $orderTotalMinor = 0,
        public readonly string $currencyCode = 'PLN',
        public readonly ?string $paymentMethodCode = null,
        public readonly int $shipmentCount = 1,
        public readonly bool $hasTracking = false,
        public readonly int $otherLiveOrders = 0,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'shipmentId' => $this->shipmentId,
            'channelCode' => $this->channelCode,
            'orderNumber' => $this->orderNumber,
            'orderState' => $this->orderState,
            'shipmentState' => $this->shipmentState,
            'paymentState' => $this->paymentState,
            'shippingMethodCode' => $this->shippingMethodCode,
            'orderTotalMinor' => $this->orderTotalMinor,
            'currencyCode' => $this->currencyCode,
            'paymentMethodCode' => $this->paymentMethodCode,
            'shipmentCount' => $this->shipmentCount,
            'hasTracking' => $this->hasTracking,
            'otherLiveOrders' => $this->otherLiveOrders,
            'recipient' => '***',
        ];
    }
}
