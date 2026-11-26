<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Stores the courier pickup choice of a shipment draft and the drop-off point provider and
 * confirmation of a sender (ADR-0011 P10).
 *
 * polkurier_shipment gets the chosen pickup day, window, the fingerprint of the request the day was
 * fetched for and the "no courier order" flag; polkurier_sender gets the point provider, the point
 * label shown to the admin, the time the point was confirmed against the carrier and the transport and
 * environment it was confirmed in. All columns are
 * nullable without defaults and nothing is backfilled: existing drafts keep the carrier list default
 * and existing senders keep their point unconfirmed. MySQL/MariaDB only (the base class aborts on other
 * platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122050000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add the pickup choice to shipment drafts and the point provider to senders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD pickup_date DATE DEFAULT NULL, ADD pickup_time_from VARCHAR(5) DEFAULT NULL, ADD pickup_time_to VARCHAR(5) DEFAULT NULL, ADD pickup_fingerprint VARCHAR(64) DEFAULT NULL, ADD no_courier_order TINYINT DEFAULT NULL');
        $this->addSql('ALTER TABLE polkurier_sender ADD point_provider VARCHAR(64) DEFAULT NULL, ADD point_label VARCHAR(255) DEFAULT NULL, ADD point_confirmed_at DATETIME DEFAULT NULL, ADD point_confirmed_scope VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment', 'polkurier_sender');
        $this->addSql('ALTER TABLE polkurier_shipment DROP pickup_date, DROP pickup_time_from, DROP pickup_time_to, DROP pickup_fingerprint, DROP no_courier_order');
        $this->addSql('ALTER TABLE polkurier_sender DROP point_provider, DROP point_label, DROP point_confirmed_at, DROP point_confirmed_scope');
    }
}
