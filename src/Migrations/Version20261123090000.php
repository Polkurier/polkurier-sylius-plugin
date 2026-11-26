<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Reconciliation and manual release of `create_order` attempts (ADR-0013, R6 S3, decisions E1 and E8).
 *
 * - polkurier_shipment_attempt.unique_marker: 1 for `create_order` rows (backfilled), NULL for every other
 *   operation. The unique index on (operation, external_order_id) becomes unique on (operation,
 *   external_order_id, unique_marker), so an attempt id is still sent with `create_order` at most once while
 *   any number of `get_orders` checks and `release` rows may refer to it (NULLs never collide in MySQL).
 * - polkurier_shipment_attempt.account_key: SubmissionAccountKey of the profile used (sha256 hex, never a
 *   credential), NULL for rows written before S3 and for `release` rows.
 *
 * down() first DELETES every row whose operation is not `create_order` (the `get_orders` checks and the
 * `release` rows), because the restored unique (operation, external_order_id) index cannot hold several of
 * them for one attempt. That audit trail is lost on rollback; the `create_order` rows and the shipment rows
 * are kept as they are. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261123090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: attempt rows for get_orders checks and releases (unique marker, account key)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment_attempt ADD unique_marker TINYINT DEFAULT NULL, ADD account_key VARCHAR(64) DEFAULT NULL');
        $this->addSql("UPDATE polkurier_shipment_attempt SET unique_marker = 1 WHERE operation = 'create_order'");
        $this->addSql('DROP INDEX polkurier_shipment_attempt_operation_order ON polkurier_shipment_attempt');
        $this->addSql('CREATE UNIQUE INDEX polkurier_shipment_attempt_operation_order_marker ON polkurier_shipment_attempt (operation, external_order_id, unique_marker)');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment_attempt');
        $this->addSql("DELETE FROM polkurier_shipment_attempt WHERE operation <> 'create_order'");
        $this->addSql('DROP INDEX polkurier_shipment_attempt_operation_order_marker ON polkurier_shipment_attempt');
        $this->addSql('CREATE UNIQUE INDEX polkurier_shipment_attempt_operation_order ON polkurier_shipment_attempt (operation, external_order_id)');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt DROP unique_marker, DROP account_key');
    }
}
