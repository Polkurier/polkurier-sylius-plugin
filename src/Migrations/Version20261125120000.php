<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Status snapshot of a created Polkurier order (ADR-0016, R8 S2).
 *
 * - polkurier_status_code: raw `status_code` of the last successful `get_orders` reading (a status token, also an
 *   unknown one); the localized status text of the API is not stored.
 * - polkurier_status_date, delivered_at: the dates of that reading, in the application's time zone.
 * - status_checked_at, status_changed_at: last successful reading and when its code first appeared.
 * - status_next_check_at: next automatic check; NULL = none (draft, history row, final status, gave up). Indexed for the
 *   cron run's "due" query.
 * - status_failures, status_error: failed checks in a row and the category of the last one.
 *
 * Status writes never change `version`. up() schedules a first check now for the active `created` rows younger than
 * the age limit of the polling policy (45 days, frozen here as a literal); the time comes from PHP, not NOW(), as every other date the plugin writes.
 * down() drops the columns and the index: the status read so far is lost, nothing else. MySQL/MariaDB only.
 *
 * @internal
 */
final class Version20261125120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: status snapshot columns of polkurier_shipment (R8 status sync)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD polkurier_status_code VARCHAR(8) DEFAULT NULL, ADD polkurier_status_date DATETIME DEFAULT NULL,'
            . ' ADD delivered_at DATETIME DEFAULT NULL, ADD status_checked_at DATETIME DEFAULT NULL, ADD status_changed_at DATETIME DEFAULT NULL,'
            . ' ADD status_next_check_at DATETIME DEFAULT NULL, ADD status_failures SMALLINT DEFAULT 0 NOT NULL, ADD status_error VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE INDEX polkurier_shipment_status_next_check ON polkurier_shipment (status_next_check_at)');
        $this->addSql(...self::backfill('polkurier_shipment', new \DateTimeImmutable()));
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('DROP INDEX polkurier_shipment_status_next_check ON polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP polkurier_status_code, DROP polkurier_status_date, DROP delivered_at, DROP status_checked_at,'
            . ' DROP status_changed_at, DROP status_next_check_at, DROP status_failures, DROP status_error');
    }

    /**
     * The statement that schedules the first check of the active created orders younger than the age limit; public
     * for the test, which runs it on the test database.
     *
     * @return array{string, array<string, string>} the SQL and its parameters
     */
    public static function backfill(string $table, \DateTimeImmutable $now): array
    {
        return [
            'UPDATE ' . $table . " SET status_next_check_at = :now WHERE active_marker = 1 AND state = 'created'"
                . ' AND status_next_check_at IS NULL AND resolved_at >= :cutoff',
            [
                'now' => $now->format('Y-m-d H:i:s'),
                // Frozen literal, not StatusPollingPolicy::MAX_AGE_DAYS (45 when this migration was written): a migration
                // must not change meaning when the runtime constant does.
                'cutoff' => $now->modify('-45 days')->format('Y-m-d H:i:s'),
            ],
        ];
    }
}
