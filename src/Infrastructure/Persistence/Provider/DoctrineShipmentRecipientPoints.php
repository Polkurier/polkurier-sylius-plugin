<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Port\Result\RecipientPoint;
use Polkurier\SyliusPlugin\Application\Port\ShipmentRecipientPoints;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * ShipmentRecipientPoints backed by the polkurier_shipment_pickup_point table.
 *
 * Infrastructure adapter of the shipment draft (ADR-0009, ADR-0011 P11): reads the scalar columns of
 * the row of a shipment id in one query, so neither the shipment nor the point entity is hydrated.
 * A row that no longer satisfies the PickupPoint invariants is treated as no point, so the draft asks
 * for one instead of sending it. The entity class comes from the resource configuration
 * (`polkurier_sylius.model.shipment_pickup_point.class`).
 *
 * @internal
 */
final class DoctrineShipmentRecipientPoints implements ShipmentRecipientPoints
{
    /**
     * @param class-string $pickupPointClass resolved `polkurier_sylius.model.shipment_pickup_point.class`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $pickupPointClass,
    ) {
    }

    public function pointFor(int $shipmentId): ?RecipientPoint
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'point.provider',
                'point.pointId',
                'point.name',
                'point.street',
                'point.city',
                'point.postcode',
                'point.countryCode',
                'point.cashOnDelivery',
                'point.environment',
                'point.simulated',
            )
            ->from($this->pickupPointClass, 'point')
            ->where('IDENTITY(point.shipment) = :shipment')
            ->setParameter('shipment', $shipmentId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();
        $row = $rows[0] ?? null;
        if (!\is_array($row)) {
            return null;
        }

        $text = static fn (string $field): string => \is_string($row[$field] ?? null) ? $row[$field] : '';

        try {
            $point = new PickupPoint(
                $text('provider'),
                $text('pointId'),
                $text('name'),
                $text('street'),
                $text('city'),
                $text('postcode'),
                $text('countryCode'),
                true === (bool) ($row['cashOnDelivery'] ?? false),
            );
        } catch (InvalidPickupPointException) {
            return null;
        }

        $environment = $row['environment'] ?? null;
        if (\is_string($environment)) {
            $environment = ApiEnvironment::tryFrom($environment);
        }

        return new RecipientPoint(
            $point,
            $environment instanceof ApiEnvironment ? $environment : null,
            (bool) ($row['simulated'] ?? false),
        );
    }
}
