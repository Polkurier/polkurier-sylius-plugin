<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Draft;

use Polkurier\SyliusPlugin\Application\Draft\DraftSource;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * Sylius adapter that flattens one shipment and its order into the DraftSource the use case consumes.
 *
 * Keeps PrepareShipmentDraft free of Sylius models. Reads only the already loaded order, its shipping
 * address and customer; never touches order items or units (weights come from the ShipmentWeights
 * port). Used by ShipmentDraftProvider.
 *
 * Cash on delivery inputs (P7): the order total and currency are plain columns, the last payment's
 * method and the shipment count read the payments and shipments collections, which are lazy and
 * cost at most one query each. The number of other live Polkurier orders of the shipment (ADR-0024) comes from
 * DetachedOrdersProvider, one indexed query per shipment and request; the adapter adds no other queries.
 *
 * @internal
 */
final class ShipmentDraftSourceFactory
{
    /**
     * @param DetachedOrdersProvider|null $detachedOrders live detached orders of a shipment (ADR-0024); null counts none,
     *                                                    for callers outside the admin container such as unit tests
     */
    public function __construct(private readonly ?DetachedOrdersProvider $detachedOrders = null)
    {
    }

    /**
     * @param ShipmentInterface $shipment persisted shipment of a placed order
     *
     * @throws \InvalidArgumentException when the shipment has no integer id, order or channel; the message holds no personal data
     */
    public function fromShipment(ShipmentInterface $shipment): DraftSource
    {
        $shipmentId = $shipment->getId();
        if (!is_int($shipmentId)) {
            throw new \InvalidArgumentException('The shipment has no integer id.');
        }

        $order = $shipment->getOrder();
        if (!$order instanceof OrderInterface) {
            throw new \InvalidArgumentException(sprintf('Shipment %d has no order.', $shipmentId));
        }

        $channelCode = $order->getChannel()?->getCode();
        if (null === $channelCode || '' === $channelCode) {
            throw new \InvalidArgumentException(sprintf('The order of shipment %d has no channel.', $shipmentId));
        }

        $address = $order->getShippingAddress();
        $customer = $order->getCustomer();

        return new DraftSource(
            $shipmentId,
            $channelCode,
            $order->getNumber() ?? '',
            $order->getState(),
            $shipment->getState() ?? '',
            $order->getPaymentState() ?? '',
            $shipment->getMethod()?->getCode(),
            $address?->getFirstName() ?? '',
            $address?->getLastName() ?? '',
            $address?->getCompany() ?? '',
            $address?->getStreet() ?? '',
            $address?->getPostcode() ?? '',
            $address?->getCity() ?? '',
            $address?->getCountryCode() ?? '',
            $this->firstFilled($address?->getPhoneNumber(), $customer?->getPhoneNumber()),
            $customer?->getEmail() ?? '',
            $order->getTotal(),
            $order->getCurrencyCode() ?? 'PLN',
            $order->getLastPayment()?->getMethod()?->getCode(),
            count($order->getShipments()),
            '' !== trim((string) $shipment->getTracking()),
            $this->detachedOrders?->of($shipmentId)->count ?? 0,
        );
    }

    private function firstFilled(?string ...$values): string
    {
        foreach ($values as $value) {
            if (null !== $value && '' !== $value) {
                return $value;
            }
        }

        return '';
    }
}
