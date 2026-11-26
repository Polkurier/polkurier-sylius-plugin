<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Channel default cash on delivery settlement term and return method (ADR-0014, W4c, decision W4c-D1).
 *
 * - polkurier_channel_shipping_defaults.cod_settlement: CodSettlement code (S, 1D, 4D) the channel's drafts inherit; NULL = the
 *   built-in term (S).
 * - polkurier_channel_shipping_defaults.cod_return: CodReturn code (BA, PO, MB) the channel's drafts inherit; NULL = the built-in
 *   method (BA).
 *
 * Both columns are NULL and not backfilled, so existing channels keep the built-in behaviour until the admin chooses a default.
 * They are plain strings, so an unknown stored code reads back as the built-in value of that field. down() only drops the two
 * columns: defaults chosen after the upgrade are lost on rollback. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261124150000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: default cash on delivery settlement and return columns of polkurier_channel_shipping_defaults';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD cod_settlement VARCHAR(3) DEFAULT NULL, ADD cod_return VARCHAR(2) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP cod_settlement, DROP cod_return');
    }
}
