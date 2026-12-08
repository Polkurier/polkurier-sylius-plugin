<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Optimistic lock of the channel settings (SEC-07): polkurier_channel_settings.version.
 *
 * Doctrine compares the version the admin form was opened with to the stored one on every update, so two administrators
 * editing the API credentials or the active environment of one channel at the same time cannot silently overwrite each
 * other. Existing rows start at version 1 through the column default. down() drops the column without the data loss
 * guard: the version is a technical counter with no business meaning, and losing it only restarts the counting at 1
 * after a later up(). MySQL/MariaDB only.
 *
 * @internal
 */
final class Version20261127120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: optimistic-lock version of polkurier_channel_settings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_settings ADD version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_settings DROP version');
    }
}
