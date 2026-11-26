<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Carrier fields (`create_order.additional_fields`) of the shipment draft (ADR-0011 P13 S3).
 *
 * - polkurier_shipment.additional_fields: the admin's entries as a JSON map field name => value; NULL = none.
 *
 * Nothing is backfilled and there are no channel defaults (D5). MySQL/MariaDB only (the base class aborts on
 * other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add carrier fields to shipment drafts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD additional_fields JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP additional_fields');
    }
}
