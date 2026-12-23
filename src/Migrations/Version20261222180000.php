<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Queue of the automatic "ship": remembers unsuccessful attempts and keeps the due query off the history (ADR-0034).
 *
 * - polkurier_shipment.auto_ship_attempted_at: when the automatic ship of the row's Sylius shipment last failed or was
 *   refused; NULL = never. The cron run takes never attempted shipments first, then the least recently attempted ones.
 *   Nothing is excluded, counted or delayed.
 * - index on polkurier_shipment.resolved_at: event of the rule "after creation", so the due query reads the last days
 *   instead of every created order; the status rules already have the index on status_changed_at.
 *
 * Nothing is backfilled: every shipment reads as never attempted. down() drops both without the data loss guard:
 * the marker only orders the queue and is written again by the next unsuccessful attempt, while the rows stay.
 * MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261222180000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: last unsuccessful automatic ship of a shipment (shipment.auto_ship_attempted_at) and index on shipment.resolved_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD auto_ship_attempted_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX polkurier_shipment_resolved ON polkurier_shipment (resolved_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX polkurier_shipment_resolved ON polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP auto_ship_attempted_at');
    }
}
