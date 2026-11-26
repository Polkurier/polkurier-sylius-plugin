<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Creates polkurier_sender and polkurier_parcel_template (ADR-0011 D4, D5): per-channel sender
 * addresses and parcel templates, removed together with their channel.
 *
 * The unique (channel_id, default_marker) index holds at most one default per channel: the marker
 * is 1 for the default and NULL otherwise, and MySQL allows many NULLs in a unique index.
 * MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261121230000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: create sender and parcel template tables (per-channel shipment defaults)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_sender (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, name VARCHAR(64) NOT NULL, company VARCHAR(64) DEFAULT NULL, person VARCHAR(64) NOT NULL, street VARCHAR(64) NOT NULL, house_number VARCHAR(16) NOT NULL, flat_number VARCHAR(16) DEFAULT NULL, postcode VARCHAR(16) NOT NULL, city VARCHAR(64) NOT NULL, country_code VARCHAR(2) NOT NULL, email VARCHAR(128) NOT NULL, phone VARCHAR(32) NOT NULL, point_id VARCHAR(30) DEFAULT NULL, default_marker TINYINT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_9EF2179372F5A1AA (channel_id), UNIQUE INDEX polkurier_sender_channel_default (channel_id, default_marker), UNIQUE INDEX polkurier_sender_channel_name (channel_id, name), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE polkurier_parcel_template (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, name VARCHAR(64) NOT NULL, shipment_type VARCHAR(16) NOT NULL, pack_type VARCHAR(8) NOT NULL, length_cm INT NOT NULL, width_cm INT NOT NULL, height_cm INT NOT NULL, weight_grams INT NOT NULL, default_marker TINYINT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_83D8E27E72F5A1AA (channel_id), UNIQUE INDEX polkurier_parcel_template_channel_default (channel_id, default_marker), UNIQUE INDEX polkurier_parcel_template_channel_name (channel_id, name), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_sender ADD CONSTRAINT FK_9EF2179372F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_parcel_template ADD CONSTRAINT FK_83D8E27E72F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_parcel_template', 'polkurier_sender');
        $this->addSql('ALTER TABLE polkurier_parcel_template DROP FOREIGN KEY FK_83D8E27E72F5A1AA');
        $this->addSql('ALTER TABLE polkurier_sender DROP FOREIGN KEY FK_9EF2179372F5A1AA');
        $this->addSql('DROP TABLE polkurier_parcel_template');
        $this->addSql('DROP TABLE polkurier_sender');
    }
}
