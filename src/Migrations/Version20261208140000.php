<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Optimistic lock of the editable admin resources (SEC-19): a version column on polkurier_bank_account,
 * polkurier_sender, polkurier_cover_address, polkurier_shipping_method_mapping, polkurier_channel_shipping_defaults and
 * polkurier_parcel_template, following the channel settings (SEC-07, Version20261127120000).
 *
 * Doctrine compares the version the admin form was opened with to the stored one on every update, so two administrators
 * editing the same record at the same time cannot silently overwrite each other. Existing rows start at version 1
 * through the column default. down() drops the columns without the data loss guard: the version is a technical counter
 * with no business meaning, and losing it only restarts the counting at 1 after a later up(). MySQL/MariaDB only.
 *
 * @internal
 */
final class Version20261208140000 extends AbstractPluginMigration
{
    private const array TABLES = [
        'polkurier_bank_account',
        'polkurier_sender',
        'polkurier_cover_address',
        'polkurier_shipping_method_mapping',
        'polkurier_channel_shipping_defaults',
        'polkurier_parcel_template',
    ];

    public function getDescription(): string
    {
        return 'Polkurier: optimistic-lock version of the editable admin resources';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE %s ADD version INT DEFAULT 1 NOT NULL', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE %s DROP version', $table));
        }
    }
}
