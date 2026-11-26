<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Read indexes of the operation log and the order list (ADR-0018, R9 S2).
 *
 * - polkurier_shipment_attempt (started_at): the log grid's default "newest first" ordering and the date range filter.
 * - polkurier_shipment_attempt (correlation_id): lookup of one operation by the id an admin copies from a log line.
 * - polkurier_shipment_attempt (error_category, started_at): the category filter with the default ordering.
 * - polkurier_shipment (state): the order list's state filter and the dashboard counters.
 *
 * The filter by order number goes through the unique sylius_order.number and the existing (shipment_id, started_at).
 * Indexes only, no data change; down() drops them. MySQL/MariaDB only.
 *
 * @internal
 */
final class Version20261126120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: read indexes of polkurier_shipment_attempt and polkurier_shipment (R9 operation log)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX polkurier_shipment_attempt_started ON polkurier_shipment_attempt (started_at)');
        $this->addSql('CREATE INDEX polkurier_shipment_attempt_correlation ON polkurier_shipment_attempt (correlation_id)');
        $this->addSql('CREATE INDEX polkurier_shipment_attempt_error_category_started ON polkurier_shipment_attempt (error_category, started_at)');
        $this->addSql('CREATE INDEX polkurier_shipment_state ON polkurier_shipment (state)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX polkurier_shipment_state ON polkurier_shipment');
        $this->addSql('DROP INDEX polkurier_shipment_attempt_error_category_started ON polkurier_shipment_attempt');
        $this->addSql('DROP INDEX polkurier_shipment_attempt_correlation ON polkurier_shipment_attempt');
        $this->addSql('DROP INDEX polkurier_shipment_attempt_started ON polkurier_shipment_attempt');
    }
}
