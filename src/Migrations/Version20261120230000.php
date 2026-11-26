<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Creates polkurier_shipping_method_mapping (ADR-0008): one row per (channel, shipping method),
 * removed together with the channel or the shipping method.
 *
 * MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261120230000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: create shipping method mapping table (shipping method in a channel -> point service)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_shipping_method_mapping (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, shipping_method_id INT NOT NULL, service_code VARCHAR(64) NOT NULL, service_name VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_99EC962A72F5A1AA (channel_id), INDEX IDX_99EC962A5F7D6850 (shipping_method_id), UNIQUE INDEX polkurier_shipping_method_mapping_channel_method (channel_id, shipping_method_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_shipping_method_mapping ADD CONSTRAINT FK_99EC962A72F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_shipping_method_mapping ADD CONSTRAINT FK_99EC962A5F7D6850 FOREIGN KEY (shipping_method_id) REFERENCES sylius_shipping_method (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipping_method_mapping');
        $this->addSql('ALTER TABLE polkurier_shipping_method_mapping DROP FOREIGN KEY FK_99EC962A72F5A1AA');
        $this->addSql('ALTER TABLE polkurier_shipping_method_mapping DROP FOREIGN KEY FK_99EC962A5F7D6850');
        $this->addSql('DROP TABLE polkurier_shipping_method_mapping');
    }
}
