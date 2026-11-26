<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Label address templates per channel and their use in channel defaults and shipment drafts (ADR-0011 P11a).
 *
 * - polkurier_cover_address: templates of a channel, unique name in the channel, removed with the channel.
 * - polkurier_channel_shipping_defaults.default_cover_address_id: the template the channel's drafts inherit;
 *   NULL after installation, so the paid `COVER_ADDRESS_SENDER` service is never ordered without the admin
 *   choosing it. SET NULL on delete (the admin panel refuses to delete a template in use first).
 * - polkurier_shipment.cover_address_mode / cover_address_id: the draft's choice (NULL = inherit, `none`,
 *   `chosen`). SET NULL keeps the mode, so the draft reports a deleted template instead of silently printing
 *   the real sender address.
 *
 * Nothing is backfilled. MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122070000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add label address templates (cover_address) to channels and shipment drafts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_cover_address (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, name VARCHAR(64) NOT NULL, company VARCHAR(64) DEFAULT NULL, person VARCHAR(64) NOT NULL, street VARCHAR(64) NOT NULL, house_number VARCHAR(16) NOT NULL, flat_number VARCHAR(16) DEFAULT NULL, postcode VARCHAR(16) NOT NULL, city VARCHAR(64) NOT NULL, email VARCHAR(128) NOT NULL, phone VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_ADC3FC9D72F5A1AA (channel_id), UNIQUE INDEX polkurier_cover_address_channel_name (channel_id, name), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_cover_address ADD CONSTRAINT FK_ADC3FC9D72F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD default_cover_address_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD CONSTRAINT FK_C20DFBE951025C3D FOREIGN KEY (default_cover_address_id) REFERENCES polkurier_cover_address (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_C20DFBE951025C3D ON polkurier_channel_shipping_defaults (default_cover_address_id)');
        $this->addSql('ALTER TABLE polkurier_shipment ADD cover_address_mode VARCHAR(8) DEFAULT NULL, ADD cover_address_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE polkurier_shipment ADD CONSTRAINT FK_11FDE3FDEFF946A FOREIGN KEY (cover_address_id) REFERENCES polkurier_cover_address (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_11FDE3FDEFF946A ON polkurier_shipment (cover_address_id)');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_cover_address', 'polkurier_shipment', 'polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_shipment DROP FOREIGN KEY FK_11FDE3FDEFF946A');
        $this->addSql('DROP INDEX IDX_11FDE3FDEFF946A ON polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP cover_address_mode, DROP cover_address_id');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP FOREIGN KEY FK_C20DFBE951025C3D');
        $this->addSql('DROP INDEX IDX_C20DFBE951025C3D ON polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP default_cover_address_id');
        $this->addSql('ALTER TABLE polkurier_cover_address DROP FOREIGN KEY FK_ADC3FC9D72F5A1AA');
        $this->addSql('DROP TABLE polkurier_cover_address');
    }
}
