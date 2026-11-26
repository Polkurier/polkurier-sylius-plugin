<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * The admin's service choice of a shipment draft (ADR-0014 W6-D1).
 *
 * - polkurier_shipment.service_override: Polkurier service code the draft sends instead of the shipping method mapping's;
 *   NULL = the mapping's service. Only the code is stored; the name and the pickup point rule are derived on read. A value
 *   that is not a service code reads back as "no override".
 *
 * Not the submission column `service_code`: that one is written when an order is sent and cleared when the row returns
 * to `draft`, while the choice must survive a failed or cancelled order. The column is NULL and not backfilled, so
 * existing drafts keep following the mapping. down() only drops the column: choices made after the upgrade are lost on
 * rollback and those drafts follow the mapping again. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261125090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: service_override column of polkurier_shipment (the admin\'s service choice of a draft)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD service_override VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP service_override');
    }
}
