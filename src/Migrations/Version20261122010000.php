<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Creates polkurier_shipment (ADR-0011 D3, P6): the stored draft of a Sylius shipment, one active row
 * per shipment, with an optimistic-lock version.
 *
 * The unique (shipment_id, active_marker) index holds at most one active row per shipment (marker 1 while
 * active, NULL otherwise; MySQL allows many NULLs). The separate shipment_id index is the one Doctrine maps
 * for the foreign key. The shipment key is ON DELETE CASCADE only while every row is a draft; R6 must change
 * it for created orders. Deleting a sender sets sender_id to NULL (the draft falls back to the channel default).
 * MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122010000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: create the shipment table (stored shipment draft)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE polkurier_shipment (id INT AUTO_INCREMENT NOT NULL, shipment_id INT NOT NULL, sender_id INT DEFAULT NULL, state VARCHAR(32) DEFAULT 'draft' NOT NULL, active_marker TINYINT DEFAULT NULL, version INT DEFAULT 1 NOT NULL, shipment_type VARCHAR(16) DEFAULT NULL, parcel_length_cm INT DEFAULT NULL, parcel_width_cm INT DEFAULT NULL, parcel_height_cm INT DEFAULT NULL, parcel_weight_grams INT DEFAULT NULL, parcel_amount INT DEFAULT NULL, parcel_pack_type VARCHAR(16) DEFAULT NULL, description VARCHAR(255) DEFAULT NULL, street VARCHAR(64) DEFAULT NULL, house_number VARCHAR(16) DEFAULT NULL, flat_number VARCHAR(16) DEFAULT NULL, address_fingerprint VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_11FDE3FF624B39D (sender_id), INDEX IDX_11FDE3F7BE036FC (shipment_id), UNIQUE INDEX polkurier_shipment_shipment_active (shipment_id, active_marker), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE polkurier_shipment ADD CONSTRAINT FK_11FDE3F7BE036FC FOREIGN KEY (shipment_id) REFERENCES sylius_shipment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_shipment ADD CONSTRAINT FK_11FDE3FF624B39D FOREIGN KEY (sender_id) REFERENCES polkurier_sender (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP FOREIGN KEY FK_11FDE3FF624B39D');
        $this->addSql('ALTER TABLE polkurier_shipment DROP FOREIGN KEY FK_11FDE3F7BE036FC');
        $this->addSql('DROP TABLE polkurier_shipment');
    }
}
