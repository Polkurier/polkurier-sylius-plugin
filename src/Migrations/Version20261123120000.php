<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Cancellation of created Polkurier orders (ADR-0013, R6b, decisions G1, G2 and G14).
 *
 * - polkurier_shipment.cancel_requested_at: when the cancellation intent was recorded; set while the active
 *   row is `cancelling` or `cancel_unknown`, NULL otherwise.
 * - polkurier_shipment.cancelled_at: when the cancellation was recorded; set on the inactive `cancelled`
 *   history rows only.
 *
 * Both columns are NULL and not backfilled. down() only drops the two columns and keeps every row: the
 * inactive `cancelled` history rows stay invisible to an older plugin version (it reads the active row only),
 * and an active `cancelling` / `cancel_unknown` row is reported by it as blocked, so no second order can be
 * created for a shipment whose cancellation is not settled. The two timestamps are lost on rollback.
 * MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261123120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: cancellation columns of polkurier_shipment for cancel_order';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD cancel_requested_at DATETIME DEFAULT NULL, ADD cancelled_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP cancel_requested_at, DROP cancelled_at');
    }
}
