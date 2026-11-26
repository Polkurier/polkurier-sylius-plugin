<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Creates polkurier_shipment_pickup_point (ADR-0009): at most one pickup point per Sylius shipment,
 * removed together with the shipment.
 *
 * MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261121120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: create shipment pickup point table (pickup point chosen in the checkout)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_shipment_pickup_point (id INT AUTO_INCREMENT NOT NULL, shipment_id INT NOT NULL, provider VARCHAR(32) NOT NULL, point_id VARCHAR(30) NOT NULL, name VARCHAR(120) NOT NULL, street VARCHAR(120) NOT NULL, city VARCHAR(64) NOT NULL, postcode VARCHAR(12) NOT NULL, country_code VARCHAR(2) NOT NULL, cash_on_delivery TINYINT NOT NULL, environment VARCHAR(16) NOT NULL, simulated TINYINT NOT NULL, verified_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, UNIQUE INDEX polkurier_shipment_pickup_point_shipment (shipment_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_shipment_pickup_point ADD CONSTRAINT FK_974599A7BE036FC FOREIGN KEY (shipment_id) REFERENCES sylius_shipment (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment_pickup_point');
        $this->addSql('ALTER TABLE polkurier_shipment_pickup_point DROP FOREIGN KEY FK_974599A7BE036FC');
        $this->addSql('DROP TABLE polkurier_shipment_pickup_point');
    }
}
