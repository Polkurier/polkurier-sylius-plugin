<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Stores the recipient pickup point the admin set on a shipment draft (ADR-0011 P11).
 *
 * polkurier_shipment gets one nullable JSON column with the snapshot of the point confirmed by
 * `get_courier_point` (network, id, display address, country, environment, simulated flag). Nothing is
 * backfilled: existing drafts keep the point the customer chose. MySQL/MariaDB only (the base class
 * aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122060000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add the admin recipient pickup point to shipment drafts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD recipient_point JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP recipient_point');
    }
}
