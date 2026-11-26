<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Last connection test result per channel settings and environment (ADR-0018 D4/D6, R9 S8).
 *
 * One row per (channel settings, environment), unique; removed with the settings (ON DELETE CASCADE). Besides the
 * sanitized outcome it keeps a SHA-256 fingerprint of the tested profile so a credential change invalidates the row.
 * No login or token is stored. down() drops the table: only the last test results are lost. MySQL/MariaDB only.
 *
 * @internal
 */
final class Version20261126130000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: polkurier_connection_check (last connection test per channel and environment)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_connection_check (id INT AUTO_INCREMENT NOT NULL, channel_settings_id INT NOT NULL, environment VARCHAR(16) NOT NULL,'
            . ' successful TINYINT NOT NULL, failed_step VARCHAR(32) DEFAULT NULL, error_category VARCHAR(64) DEFAULT NULL, configuration_problem VARCHAR(64) DEFAULT NULL,'
            . ' simulated TINYINT NOT NULL, correlation_id VARCHAR(32) NOT NULL, host VARCHAR(255) DEFAULT NULL, profile_fingerprint VARCHAR(64) NOT NULL,'
            . ' checked_at DATETIME NOT NULL, INDEX IDX_D552249404E67A9 (channel_settings_id),'
            . ' UNIQUE INDEX polkurier_connection_check_settings_environment (channel_settings_id, environment), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_connection_check ADD CONSTRAINT FK_POLKURIER_CONNECTION_CHECK_SETTINGS FOREIGN KEY (channel_settings_id) REFERENCES polkurier_channel_settings (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_connection_check');
        $this->addSql('DROP TABLE polkurier_connection_check');
    }
}
