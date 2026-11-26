<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Additional services (`courierservice`) of the shipment draft and the channel defaults (ADR-0011 P13 S2).
 *
 * - polkurier_shipment.courier_services: the admin's choice as a JSON list of codes; NULL = inherit the
 *   channel defaults, `[]` = explicitly none.
 * - polkurier_channel_shipping_defaults.default_services: JSON list of the services the channel's drafts
 *   inherit; NULL after installation, so a paid service is never ordered without the merchant choosing it.
 *
 * Nothing is backfilled. MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122080000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add additional services to shipment drafts and channel shipping defaults';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD courier_services JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD default_services JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults', 'polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP default_services');
        $this->addSql('ALTER TABLE polkurier_shipment DROP courier_services');
    }
}
