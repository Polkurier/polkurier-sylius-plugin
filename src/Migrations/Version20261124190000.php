<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Parcel list of the shipment draft (ADR-0014, W5, decision W5-D8).
 *
 * - polkurier_shipment.parcels: JSON document `{"v":1,"rows":[{length_cm,width_cm,height_cm,weight_grams,amount,type}]}`
 *   holding the whole parcel override of the admin; NULL = no override.
 *
 * The column is NULL and not backfilled: the six legacy parcel_* columns (one parcel) stay and are read only while
 * `parcels` is NULL; a later save writes them as NULL. down() only drops the column: a parcel list chosen after the
 * upgrade is lost on rollback (the older code reads the legacy columns, which are NULL, so the draft falls back to the
 * computed parcel). MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261124190000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: parcels JSON column of polkurier_shipment for the multi-parcel draft';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD parcels JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP parcels');
    }
}
