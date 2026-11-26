<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Creates polkurier_channel_settings (ADR-0007): one row per channel, removed with the channel.
 *
 * MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261120120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: create channel settings table (sandbox and production profiles, encrypted tokens)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_channel_settings (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, active_environment VARCHAR(16) NOT NULL, sandbox_api_url VARCHAR(255) DEFAULT NULL, sandbox_login VARCHAR(255) DEFAULT NULL, sandbox_token LONGTEXT DEFAULT NULL, production_api_url VARCHAR(255) DEFAULT NULL, production_login VARCHAR(255) DEFAULT NULL, production_token LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_65E4948372F5A1AA (channel_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_channel_settings ADD CONSTRAINT FK_65E4948372F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_settings');
        $this->addSql('ALTER TABLE polkurier_channel_settings DROP FOREIGN KEY FK_65E4948372F5A1AA');
        $this->addSql('DROP TABLE polkurier_channel_settings');
    }
}
