<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Finished runs of the automatic status checks (R8 S6, ADR-0016 telemetry).
 *
 * One row per run of `polkurier:shipments:sync-statuses` that took the run lock: times, stop reason, counters, and the
 * API hosts and channel/environment pairs it stopped. No order data. Indexed by (simulated, finished_at) for the
 * "newest run" read of the admin's status card and for the 30-day retention delete done by the store itself.
 * down() drops the table: only the run history is lost. MySQL/MariaDB only.
 *
 * @internal
 */
final class Version20261126090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: polkurier_status_sync_run (R8 status sync telemetry)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_status_sync_run (id INT AUTO_INCREMENT NOT NULL, correlation_id VARCHAR(32) NOT NULL, simulated TINYINT NOT NULL,'
            . ' started_at DATETIME NOT NULL, finished_at DATETIME NOT NULL, stop_reason VARCHAR(32) NOT NULL, due_count INT NOT NULL, checked_count INT NOT NULL,'
            . ' changed_count INT NOT NULL, waybills_filled_count INT NOT NULL, failed_count INT NOT NULL, skipped_count INT NOT NULL, not_reached_count INT NOT NULL,'
            . ' stopped_hosts JSON DEFAULT NULL, stopped_profiles JSON DEFAULT NULL, INDEX polkurier_status_sync_run_simulated_finished (simulated, finished_at),'
            . ' PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_status_sync_run');
        $this->addSql('DROP TABLE polkurier_status_sync_run');
    }
}
