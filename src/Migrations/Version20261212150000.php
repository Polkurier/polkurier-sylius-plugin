<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Per-channel switch for shipment tracking on the customer account order page (ADR-0025 K2).
 *
 * - polkurier_channel_shipping_defaults.customer_tracking_enabled: 1 = the account order page of the channel's orders shows
 *   the Polkurier status, waybill numbers and tracking link of each shipment; 0 = nothing is shown.
 *
 * The column defaults to 0 and is not backfilled, so existing channels show no tracking until the admin turns it on (a
 * channel without a row shows none either). down() drops the column, so a choice made after the upgrade is lost on
 * rollback; it is guarded like the other settings columns of the table. MySQL/MariaDB only (the base class aborts on other
 * platforms).
 *
 * @internal
 */
final class Version20261212150000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: customer tracking switch column of polkurier_channel_shipping_defaults';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD customer_tracking_enabled TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP customer_tracking_enabled');
    }
}
