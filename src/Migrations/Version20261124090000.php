<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Full recipient override of the shipment draft (ADR-0014, W3, decisions W3-D1 and W3-D3).
 *
 * - polkurier_shipment.recipient_override: JSON object (version 1) holding only the recipient fields the admin
 *   changed; NULL = no recipient override.
 * - polkurier_shipment.recipient_fingerprint: opaque fingerprint of the order recipient data the override was made for.
 *
 * Both columns are NULL and not backfilled: the legacy street, house_number, flat_number and address_fingerprint columns
 * stay and are read as a fallback while recipient_override is NULL; the plugin writes them as NULL from now on (their
 * cleanup is a later migration). down() only drops the two columns: a recipient override entered after the upgrade is
 * lost on rollback and the draft falls back to the order recipient. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261124090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: recipient override columns of polkurier_shipment for the editable draft recipient';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment ADD recipient_override JSON DEFAULT NULL, ADD recipient_fingerprint VARCHAR(80) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP recipient_override, DROP recipient_fingerprint');
    }
}
