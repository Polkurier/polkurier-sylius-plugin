<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentPickupPointRepositoryInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;

/**
 * The single check behind every checkout validation layer of pickup points (ADR-0009, decisions 9 and 10).
 *
 * A shipment whose method is a point method in the order's channel needs a stored point of the method's
 * provider, in the shipping address country, confirmed under the channel's active environment, and not
 * simulated unless the installation runs the `mock` transport. Reads the database only (one query for
 * the order's points, one per distinct method, the channel settings once), never the API: the shipping
 * step, its re-renders and the order completion must not depend on Polkurier being reachable.
 *
 * @internal
 */
final class PickupPointRequirement
{
    /**
     * @param ShipmentPickupPointRepositoryInterface<ShipmentPickupPointInterface> $points
     * @param string                                                                 $transport configured transport name (`mock` or `http`)
     */
    public function __construct(
        private readonly PointMethodResolver $methods,
        private readonly ShipmentPickupPointRepositoryInterface $points,
        private readonly ApiProfileProvider $profiles,
        private readonly string $transport,
    ) {
    }

    /**
     * Checks every shipment of an order against its method as currently set on the shipment (also a
     * method just submitted in the shipping step form and not flushed yet).
     *
     * @param OrderInterface $order cart in checkout or order being completed
     *
     * @return list<PickupPointViolation> empty when every point method has a valid point
     */
    public function violations(OrderInterface $order): array
    {
        $channelCode = $order->getChannel()?->getCode();
        if (null === $channelCode) {
            return [];
        }

        $required = [];
        foreach ($order->getShipments() as $shipment) {
            $methodCode = $shipment->getMethod()?->getCode();
            $method = null === $methodCode ? null : $this->methods->resolve($channelCode, $methodCode);
            if (null !== $method) {
                $required[] = [$shipment, $method];
            }
        }
        if ([] === $required) {
            return [];
        }

        $environment = $this->activeEnvironment($channelCode);
        $stored = null === $order->getId() ? [] : $this->points->findByOrder($order);
        $country = $order->getShippingAddress()?->getCountryCode();

        $violations = [];
        foreach ($required as [$shipment, $method]) {
            $shipmentId = $shipment->getId();
            $reason = $this->check($method, null === $shipmentId ? null : ($stored[$shipmentId] ?? null), $environment, $country);
            if (null !== $reason) {
                $violations[] = new PickupPointViolation($shipment, $reason);
            }
        }

        return $violations;
    }

    /**
     * Describes the point of one cart shipment against each of the given methods, for the point block
     * of the shipping step; the same rules as violations(). The shipping form is not re-rendered when
     * the customer picks another method, so the block prepares every point method of the shipment.
     * Reads the shipment's point and the channel settings once, whatever the number of methods.
     *
     * @param OrderInterface    $order       cart in checkout
     * @param ShipmentInterface $shipment    shipment of that cart
     * @param list<string>      $methodCodes methods offered for the shipment
     *
     * @return array<string, ShipmentPointCheck> by method code; methods needing no point are left out
     */
    public function checkShipment(OrderInterface $order, ShipmentInterface $shipment, array $methodCodes): array
    {
        $channelCode = $order->getChannel()?->getCode();
        if (null === $channelCode) {
            return [];
        }

        $methods = [];
        foreach ($methodCodes as $methodCode) {
            $method = $this->methods->resolve($channelCode, $methodCode);
            if (null !== $method) {
                $methods[$methodCode] = $method;
            }
        }
        if ([] === $methods) {
            return [];
        }

        $row = null === $shipment->getId() ? null : $this->points->findOneByShipment($shipment);
        $point = self::readPoint($row);
        $simulated = null !== $point && true === $row?->isSimulated();
        $environment = $this->activeEnvironment($channelCode);
        $country = $order->getShippingAddress()?->getCountryCode();

        $checks = [];
        foreach ($methods as $methodCode => $method) {
            $checks[$methodCode] = new ShipmentPointCheck($method, $point, $simulated, $this->check($method, $row, $environment, $country));
        }

        return $checks;
    }

    /**
     * Describes the point of every saved shipment of an order whose current method is a point method,
     * for the order summary of the checkout: a point is shown there only when it still satisfies its
     * method, under the same rules as violations(). Reads the order's points in one query and the
     * channel settings once, whatever the number of shipments; nothing when no method needs a point.
     *
     * @param OrderInterface $order cart in checkout or placed order
     *
     * @return array<int, ShipmentPointCheck> by shipment id; shipments needing no point are left out
     */
    public function checkOrder(OrderInterface $order): array
    {
        $channelCode = $order->getChannel()?->getCode();
        if (null === $channelCode || null === $order->getId()) {
            return [];
        }

        $required = [];
        foreach ($order->getShipments() as $shipment) {
            $shipmentId = $shipment->getId();
            $methodCode = $shipment->getMethod()?->getCode();
            $method = null === $shipmentId || null === $methodCode ? null : $this->methods->resolve($channelCode, $methodCode);
            if (null !== $method) {
                $required[$shipmentId] = $method;
            }
        }
        if ([] === $required) {
            return [];
        }

        $environment = $this->activeEnvironment($channelCode);
        $stored = $this->points->findByOrder($order);
        $country = $order->getShippingAddress()?->getCountryCode();

        $checks = [];
        foreach ($required as $shipmentId => $method) {
            $row = $stored[$shipmentId] ?? null;
            $point = self::readPoint($row);
            $checks[$shipmentId] = new ShipmentPointCheck(
                $method,
                $point,
                null !== $point && true === $row?->isSimulated(),
                $this->check($method, $row, $environment, $country),
            );
        }

        return $checks;
    }

    /** The stored point, or null when there is no row or its columns no longer make a valid point. */
    private static function readPoint(?ShipmentPickupPointInterface $row): ?PickupPoint
    {
        try {
            return $row?->getPoint();
        } catch (InvalidPickupPointException) {
            return null;
        }
    }

    private function check(PointMethod $method, ?ShipmentPickupPointInterface $row, ?ApiEnvironment $environment, ?string $country): ?PickupPointViolationReason
    {
        if (null === $method->provider) {
            return PickupPointViolationReason::UnsupportedService;
        }
        if (null === $environment) {
            return PickupPointViolationReason::NotConfigured;
        }

        $point = self::readPoint($row);
        if (null === $row || null === $point) {
            return PickupPointViolationReason::Missing;
        }

        return match (true) {
            $point->getProvider() !== $method->provider => PickupPointViolationReason::ProviderMismatch,
            $row->getEnvironment() !== $environment => PickupPointViolationReason::EnvironmentMismatch,
            $row->isSimulated() && !ApiTransport::isSimulated($this->transport) => PickupPointViolationReason::SimulatedPoint,
            null === $country || $point->getCountryCode() !== strtoupper($country) => PickupPointViolationReason::CountryMismatch,
            default => null,
        };
    }

    private function activeEnvironment(string $channelCode): ?ApiEnvironment
    {
        try {
            return $this->profiles->getActiveEnvironment($channelCode);
        } catch (ConfigurationException) {
            return null;
        }
    }
}
