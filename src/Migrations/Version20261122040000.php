<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Adds the channel shipping defaults (ADR-0011 D5, D12, slice P9): the unit of the variant weights,
 * the contents description template and the default insurance of shipment drafts, one row per channel.
 *
 * No SQL defaults and no backfill: a channel without a row uses the built-in defaults (kilograms,
 * "Zamowienie {number}", no insurance), so existing installations keep the pre-P9 drafts. The row is
 * removed with its channel by ON DELETE CASCADE. MySQL/MariaDB only (the base class aborts on other
 * platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122040000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add the channel shipping defaults';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_channel_shipping_defaults (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, weight_unit VARCHAR(8) NOT NULL, description_template VARCHAR(64) NOT NULL, insurance_mode VARCHAR(16) NOT NULL, insurance_amount_minor INT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_C20DFBE972F5A1AA (channel_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD CONSTRAINT FK_C20DFBE972F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP FOREIGN KEY FK_C20DFBE972F5A1AA');
        $this->addSql('DROP TABLE polkurier_channel_shipping_defaults');
    }
}
