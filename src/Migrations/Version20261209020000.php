<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Per-channel switch for carrier logos at the shop's shipping step (ADR-0020).
 *
 * - polkurier_channel_shipping_defaults.carrier_logos_enabled: 1 = the channel's shipping step shows the carrier logo next to
 *   shipping methods mapped to a Polkurier service; 0 = no logos.
 *
 * The column defaults to 0 and is not backfilled, so existing channels show no logos until the admin turns them on (a channel
 * without a row shows none either). down() drops the column, so a choice made after the upgrade is lost on rollback; it is
 * guarded like the other settings columns of the table. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261209020000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: carrier logos switch column of polkurier_channel_shipping_defaults';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD carrier_logos_enabled TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP carrier_logos_enabled');
    }
}
