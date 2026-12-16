<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Keeps the pickup point an order was sent to, so the customer sees where the parcel really goes (ADR-0035 S5, K17).
 *
 * - polkurier_shipment.sent_point: JSON with the public data of the recipient point (network, id, name, address),
 *   written by the claim together with the frozen request. NULL for a draft and for a courier service. It is a
 *   submission column: copied to a detached or cancelled row and cleared when the row returns to draft. Retention keeps
 *   it (no recipient data in it).
 *
 * Nothing is backfilled here; Version20261216090100 fills the certain cases of orders sent before. down() drops the
 * column, guarded like the other plugin tables. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261216090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: pickup point an order was sent to (shipment.sent_point)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD sent_point JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP sent_point');
    }
}
