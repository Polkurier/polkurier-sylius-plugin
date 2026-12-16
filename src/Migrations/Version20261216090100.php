<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Fills `polkurier_shipment.sent_point` of orders sent before Version20261216090000, only where the point is certain
 * (ADR-0035 S5.2, K17).
 *
 * A row counts when it is in a sent state (`submitting`, `unknown`, `created`, `cancelling`, `cancel_unknown`), slot or
 * detached, and its sent_point is still NULL. Its point is taken from:
 * 1. the checkout point of the shipment (`polkurier_shipment_pickup_point`), when the frozen request still names that
 *    point (`request_snapshot` → `recipient.point_id`), or, once retention cleared the request, when the row is the slot,
 *    the admin set no point (`recipient_point` IS NULL; draft columns cannot change while an order lives) and the
 *    service sent belongs to the point's network in the default list of PointServiceRegistry as of this migration;
 * 2. the admin's point on the slot (`recipient_point`), when the frozen request names that point.
 * Every other row stays NULL and shows no point to the customer: "nothing rather than a wrong address". Services added
 * by `additional_point_services` are not in the frozen list, so only rows with a frozen request reach them.
 *
 * The statements only fill NULL values and are therefore idempotent; they do not touch `version` or `updated_at`.
 * down() changes nothing: Version20261216090000 drops the column. MySQL/MariaDB only (the base class aborts on other
 * platforms); JSON_EXTRACT, JSON_UNQUOTE and JSON_OBJECT exist in MySQL 5.7+ and MariaDB 10.2+.
 *
 * @internal
 */
final class Version20261216090100 extends AbstractPluginMigration
{
    /** Point network of each default point service: PointServiceRegistry::DEFAULT_SERVICES on 2026-12-16, frozen. */
    private const NETWORK_SERVICES = [
        'INPOST_PACZKOMAT' => ['INPOST_PACZKOMAT', 'INPOST_PACZKOMAT_ALLEGRO', 'INPOST_PACZKOMAT_ECONOMY'],
        'INPOST_INTERNATIONAL' => ['INPOST_INTERNATIONAL'],
        'PACZKA_W_RUCHU' => ['PACZKA_W_RUCHU', 'ORLEN_POINT_POINT'],
        'POCZTEX_PUNKT' => ['POCZTEX_KURIER_PUNKT', 'POCZTEX_KURIER_PUNKT_ALLEGRO', 'POCZTEX_PUNKT_PUNKT', 'POCZTEX_PUNKT_PUNKT_ALLEGRO'],
        'DHL_POINT' => ['DHL_POINT'],
        'DPD_POINT' => ['DPD_POINT', 'DPD_COURIER_POINT'],
        'UPS_AP_POINT_POINT' => ['UPS_AP_COURIER_POINT', 'UPS_AP_POINT_POINT'],
        'FEDEX_DTR' => ['FEDEX_DTR'],
    ];

    private const SENT_STATES = "('submitting', 'unknown', 'created', 'cancelling', 'cancel_unknown')";

    private const SENT_POINT_ID = "JSON_UNQUOTE(JSON_EXTRACT(ps.request_snapshot, '$.recipient.point_id'))";

    public function getDescription(): string
    {
        return 'Polkurier: backfill the sent pickup point of orders sent before (certain cases only)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::backfillStatements() as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        // Nothing to undo: the previous migration drops the column.
    }

    /**
     * The UPDATE statements of the backfill, in the shape SentPointJson reads (`{"v":1,"provider",...,"country"}`).
     *
     * Public so the integration test runs the exact SQL on rows of the test database.
     *
     * @return list<string>
     */
    public static function backfillStatements(): array
    {
        $network = [];
        foreach (self::NETWORK_SERVICES as $provider => $services) {
            $network[] = "(pp.provider = '" . $provider . "' AND ps.service_code IN ('" . implode("', '", $services) . "'))";
        }

        return [
            'UPDATE polkurier_shipment ps INNER JOIN polkurier_shipment_pickup_point pp ON pp.shipment_id = ps.shipment_id'
                . " SET ps.sent_point = JSON_OBJECT('v', 1, 'provider', pp.provider, 'id', pp.point_id, 'name', pp.name,"
                . " 'street', pp.street, 'city', pp.city, 'postcode', pp.postcode, 'country', pp.country_code)"
                . ' WHERE ps.sent_point IS NULL AND ps.state IN ' . self::SENT_STATES
                . ' AND ((ps.request_snapshot IS NOT NULL AND ' . self::SENT_POINT_ID . ' = pp.point_id)'
                . ' OR (ps.request_snapshot IS NULL AND ps.active_marker = 1 AND ps.recipient_point IS NULL AND (' . implode(' OR ', $network) . ')))',
            "UPDATE polkurier_shipment ps SET ps.sent_point = JSON_OBJECT('v', 1,"
                . " 'provider', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.provider')), 'id', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.id')),"
                . " 'name', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.name')), 'street', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.street')),"
                . " 'city', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.city')), 'postcode', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.postcode')),"
                . " 'country', JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.country')))"
                . ' WHERE ps.sent_point IS NULL AND ps.state IN ' . self::SENT_STATES . ' AND ps.active_marker = 1'
                . ' AND ps.recipient_point IS NOT NULL AND ps.request_snapshot IS NOT NULL'
                . ' AND ' . self::SENT_POINT_ID . " = JSON_UNQUOTE(JSON_EXTRACT(ps.recipient_point, '$.id'))",
        ];
    }
}
