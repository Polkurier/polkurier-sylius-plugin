<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Polkurier\SyliusPlugin\Application\Port\ShipmentTrackingWriter;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Polkurier\SyliusPlugin\Application\Tracking\TrackingWrite;

/**
 * ShipmentTrackingWriter over `sylius_shipment.tracking` (ADR-0013 S4, F2, F4, F6).
 *
 * Infrastructure adapter behind the SyncShipmentTracking use case. One conditional UPDATE on the DBAL
 * connection sets the tracking code only when the shipment is `ready` or `shipped` and the field is NULL
 * or blank, so the database is the arbiter of the race with a shop operator typing a number. ORM events and
 * Gedmo timestamps are bypassed on purpose: `updated_at` is set explicitly and the shipment state, the order
 * and every amount are never touched. When nothing is updated a single SELECT tells the cases apart; the
 * stored tracking text is only compared with the waybill and never returned, logged or put into exceptions.
 * All values are bound parameters. Clearing after a cancelled order (R6b, F14) is the mirror image: one conditional
 * UPDATE that empties the field only when it equals the waybill exactly (plain string comparison, no trimming) and the
 * shipment is not `shipped`. Replacing the waybill of a cancelled order (ADR-0013, annex 2026-12-15 J4) is one
 * conditional UPDATE matching the field against the given stale waybills with the same plain comparison. `updated_at` is written in the application's time zone, as Sylius and the plugin's other
 * stores write their dates, whatever the zone of the given time.
 *
 * @internal
 */
final class DoctrineShipmentTrackingWriter implements ShipmentTrackingWriter
{
    private const TABLE = 'sylius_shipment';

    /** Shipment states that may receive a waybill (F6); fixed literals, mirrored in the UPDATE below. */
    private const WRITABLE_STATES = ['ready', 'shipped'];

    public function __construct(private readonly Connection $connection)
    {
    }

    public function writeIfEmpty(int $shipmentId, string $waybill, \DateTimeImmutable $now): TrackingWrite
    {
        $affected = $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET tracking = :waybill, updated_at = :now'
            . ' WHERE id = :id AND state IN (\'ready\', \'shipped\') AND (tracking IS NULL OR TRIM(tracking) = \'\')',
            ['waybill' => $waybill, 'now' => self::stored($now), 'id' => $shipmentId],
            ['waybill' => Types::STRING, 'now' => Types::DATETIME_IMMUTABLE, 'id' => Types::INTEGER],
        );
        if ($affected > 0) {
            return TrackingWrite::Written;
        }

        $row = $this->connection->fetchAssociative(
            'SELECT state, tracking FROM ' . self::TABLE . ' WHERE id = :id',
            ['id' => $shipmentId],
            ['id' => Types::INTEGER],
        );
        if (false === $row || !\in_array($row['state'], self::WRITABLE_STATES, true)) {
            return TrackingWrite::NotEligible;
        }

        return $row['tracking'] === $waybill ? TrackingWrite::AlreadySet : TrackingWrite::KeptOther;
    }

    public function clearIfMatches(int $shipmentId, string $waybill, \DateTimeImmutable $now): TrackingClear
    {
        $affected = $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET tracking = NULL, updated_at = :now'
            . ' WHERE id = :id AND tracking = :waybill AND state <> \'shipped\'',
            ['waybill' => $waybill, 'now' => self::stored($now), 'id' => $shipmentId],
            ['waybill' => Types::STRING, 'now' => Types::DATETIME_IMMUTABLE, 'id' => Types::INTEGER],
        );
        if ($affected > 0) {
            return TrackingClear::Cleared;
        }

        $row = $this->connection->fetchAssociative(
            'SELECT state, tracking FROM ' . self::TABLE . ' WHERE id = :id',
            ['id' => $shipmentId],
            ['id' => Types::INTEGER],
        );
        if (false === $row) {
            return TrackingClear::NotEligible;
        }

        return $row['tracking'] === $waybill && 'shipped' === $row['state'] ? TrackingClear::Shipped : TrackingClear::NotOurs;
    }

    public function replaceIfStale(int $shipmentId, array $staleWaybills, string $waybill, \DateTimeImmutable $now): bool
    {
        if ([] === $staleWaybills) {
            return false;
        }

        return $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET tracking = :waybill, updated_at = :now'
            . ' WHERE id = :id AND state IN (\'ready\', \'shipped\') AND tracking IN (:stale)',
            ['waybill' => $waybill, 'now' => self::stored($now), 'id' => $shipmentId, 'stale' => $staleWaybills],
            ['waybill' => Types::STRING, 'now' => Types::DATETIME_IMMUTABLE, 'id' => Types::INTEGER, 'stale' => ArrayParameterType::STRING],
        ) > 0;
    }

    /** The time as Sylius stores `updated_at`: wall time in the application's time zone (DBAL does not convert). */
    private static function stored(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
