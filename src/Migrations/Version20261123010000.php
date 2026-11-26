<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Persistence of `create_order` (ADR-0013, R6 S1).
 *
 * - polkurier_shipment: the submission columns (environment, frozen request, external_* pair, order
 *   number, waybills, prices, timestamps), all NULL and not backfilled; a unique index on
 *   external_order_id and an index on order_number.
 * - polkurier_shipment.shipment_id: the foreign key changes from ON DELETE CASCADE to RESTRICT (D9), so
 *   a created order cannot vanish with its Sylius shipment. down() restores CASCADE.
 * - polkurier_shipment_attempt: the audit trail, one row per operation, unique per (operation,
 *   external_order_id). Deleting the draft row sets polkurier_shipment_id to NULL (the attempt survives),
 *   deleting an admin user sets admin_user_id to NULL, deleting a Sylius shipment is refused.
 *
 * Request and response bodies, API texts and credentials are never stored. MySQL/MariaDB only (the base
 * class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261123010000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: submission columns, RESTRICT shipment key and attempt table for create_order';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment DROP FOREIGN KEY FK_11FDE3F7BE036FC');
        $this->addSql('ALTER TABLE polkurier_shipment ADD environment VARCHAR(16) DEFAULT NULL, ADD service_code VARCHAR(64) DEFAULT NULL, ADD request_snapshot JSON DEFAULT NULL, ADD request_fingerprint VARCHAR(64) DEFAULT NULL, ADD external_application_id VARCHAR(50) DEFAULT NULL, ADD external_order_id VARCHAR(50) DEFAULT NULL, ADD correlation_id VARCHAR(32) DEFAULT NULL, ADD order_number VARCHAR(32) DEFAULT NULL, ADD waybills JSON DEFAULT NULL, ADD tracking_url VARCHAR(500) DEFAULT NULL, ADD shipment_code VARCHAR(64) DEFAULT NULL, ADD consign_id VARCHAR(64) DEFAULT NULL, ADD net_price_minor INT DEFAULT NULL, ADD gross_price_minor INT DEFAULT NULL, ADD unpaid_amount_minor INT DEFAULT NULL, ADD is_paid TINYINT DEFAULT NULL, ADD simulated TINYINT DEFAULT NULL, ADD submitted_at DATETIME DEFAULT NULL, ADD resolved_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX polkurier_shipment_external_order ON polkurier_shipment (external_order_id)');
        $this->addSql('CREATE INDEX polkurier_shipment_order_number ON polkurier_shipment (order_number)');
        $this->addSql('ALTER TABLE polkurier_shipment ADD CONSTRAINT FK_11FDE3F7BE036FC FOREIGN KEY (shipment_id) REFERENCES sylius_shipment (id) ON DELETE RESTRICT');

        $this->addSql('CREATE TABLE polkurier_shipment_attempt (id INT AUTO_INCREMENT NOT NULL, shipment_id INT NOT NULL, polkurier_shipment_id INT DEFAULT NULL, admin_user_id INT DEFAULT NULL, operation VARCHAR(32) NOT NULL, environment VARCHAR(16) NOT NULL, host VARCHAR(255) NOT NULL, external_application_id VARCHAR(50) NOT NULL, external_order_id VARCHAR(50) NOT NULL, correlation_id VARCHAR(32) NOT NULL, result VARCHAR(16) NOT NULL, error_category VARCHAR(32) DEFAULT NULL, api_error_code VARCHAR(64) DEFAULT NULL, api_status_code INT DEFAULT NULL, field_paths JSON DEFAULT NULL, request_sent TINYINT DEFAULT NULL, may_have_been_applied TINYINT DEFAULT NULL, simulated TINYINT NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, INDEX IDX_455432C7BE036FC (shipment_id), INDEX IDX_455432CDBC582F8 (polkurier_shipment_id), INDEX IDX_455432C6352511C (admin_user_id), INDEX polkurier_shipment_attempt_shipment_started (shipment_id, started_at), UNIQUE INDEX polkurier_shipment_attempt_operation_order (operation, external_order_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt ADD CONSTRAINT FK_455432C7BE036FC FOREIGN KEY (shipment_id) REFERENCES sylius_shipment (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt ADD CONSTRAINT FK_455432CDBC582F8 FOREIGN KEY (polkurier_shipment_id) REFERENCES polkurier_shipment (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt ADD CONSTRAINT FK_455432C6352511C FOREIGN KEY (admin_user_id) REFERENCES sylius_admin_user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment_attempt', 'polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt DROP FOREIGN KEY FK_455432C6352511C');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt DROP FOREIGN KEY FK_455432CDBC582F8');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt DROP FOREIGN KEY FK_455432C7BE036FC');
        $this->addSql('DROP TABLE polkurier_shipment_attempt');

        $this->addSql('ALTER TABLE polkurier_shipment DROP FOREIGN KEY FK_11FDE3F7BE036FC');
        $this->addSql('DROP INDEX polkurier_shipment_order_number ON polkurier_shipment');
        $this->addSql('DROP INDEX polkurier_shipment_external_order ON polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP environment, DROP service_code, DROP request_snapshot, DROP request_fingerprint, DROP external_application_id, DROP external_order_id, DROP correlation_id, DROP order_number, DROP waybills, DROP tracking_url, DROP shipment_code, DROP consign_id, DROP net_price_minor, DROP gross_price_minor, DROP unpaid_amount_minor, DROP is_paid, DROP simulated, DROP submitted_at, DROP resolved_at');
        $this->addSql('ALTER TABLE polkurier_shipment ADD CONSTRAINT FK_11FDE3F7BE036FC FOREIGN KEY (shipment_id) REFERENCES sylius_shipment (id) ON DELETE CASCADE');
    }
}
