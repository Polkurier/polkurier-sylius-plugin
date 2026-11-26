<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Cash on delivery settlement term and return method of the shipment draft (ADR-0014, W4, decisions W4-D1 and W4-D2).
 *
 * - polkurier_shipment.cod_settlement: CodSettlement code chosen by the admin (S, 1D, 4D); NULL = inherit the default term.
 * - polkurier_shipment.cod_return: CodReturn code chosen by the admin (BA, PO, MB); NULL = inherit the default method.
 *
 * Both columns are NULL and not backfilled: existing drafts keep the default term and method. They are plain strings, so
 * an unknown stored code reads back as "inherit". down() only drops the two columns: a term or method chosen after the
 * upgrade is lost on rollback and the draft falls back to the defaults. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261124120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: cash on delivery settlement and return columns of polkurier_shipment for the editable draft';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD cod_settlement VARCHAR(3) DEFAULT NULL, ADD cod_return VARCHAR(2) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP cod_settlement, DROP cod_return');
    }
}
