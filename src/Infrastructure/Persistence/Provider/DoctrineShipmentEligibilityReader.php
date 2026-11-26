<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;
use Polkurier\SyliusPlugin\Application\Port\ShipmentEligibilityReader;

/**
 * ShipmentEligibilityReader over `sylius_shipment` and `sylius_order` (SEC-2, audit finding L-7).
 *
 * Infrastructure adapter behind CreateShipment. One SELECT by primary key on the DBAL connection, so the
 * states come from the database and not from the ORM identity map, which still holds the shipment loaded at
 * the start of the request. Read only; the id is a bound parameter.
 *
 * @internal
 */
final class DoctrineShipmentEligibilityReader implements ShipmentEligibilityReader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function eligibility(int $shipmentId): DraftEligibility
    {
        $row = $this->connection->fetchAssociative(
            'SELECT s.state AS shipment_state, o.state AS order_state FROM sylius_shipment s'
            . ' LEFT JOIN sylius_order o ON o.id = s.order_id WHERE s.id = :id',
            ['id' => $shipmentId],
            ['id' => Types::INTEGER],
        );
        if (false === $row) {
            return DraftEligibility::Closed;
        }

        return DraftEligibility::of(
            \is_string($row['order_state']) ? $row['order_state'] : null,
            \is_string($row['shipment_state']) ? $row['shipment_state'] : null,
        );
    }
}
