<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Customer e-mails about the Polkurier status of a shipment (ADR-0027).
 *
 * - polkurier_channel_shipping_defaults.customer_status_emails: JSON list of the status codes the channel e-mails its
 *   customers about (K2, K3); NULL = none. customer_status_emails_since: when that list was last changed (K9); only status
 *   changes observed from then on are e-mailed, so turning the feature on never mails the backlog.
 * - polkurier_status_email: the log, one row per pair (external order id, status code), unique (K4). No address and no
 *   content (K15); rows older than 90 days are deleted by the sync run itself.
 * - polkurier_shipment.status_changed_at gets an index, so the "due e-mails" query reads only the recent changes.
 *
 * Nothing is backfilled: every channel e-mails nothing until the admin picks statuses. down() drops the columns and the
 * table, guarded like the other settings and log tables. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261213090000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: customer status e-mails (channel status list, polkurier_status_email log, status_changed_at index)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD customer_status_emails JSON DEFAULT NULL, ADD customer_status_emails_since DATETIME DEFAULT NULL');
        $this->addSql('CREATE TABLE polkurier_status_email (id INT AUTO_INCREMENT NOT NULL, external_order_id VARCHAR(50) NOT NULL, status_code VARCHAR(8) NOT NULL,'
            . ' state VARCHAR(16) NOT NULL, attempts SMALLINT DEFAULT 1 NOT NULL, correlation_id VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL,'
            . ' finished_at DATETIME DEFAULT NULL, INDEX polkurier_status_email_created (created_at),'
            . ' UNIQUE INDEX polkurier_status_email_order_status (external_order_id, status_code), PRIMARY KEY(id))'
            . ' DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE INDEX polkurier_shipment_status_changed ON polkurier_shipment (status_changed_at)');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults');
        $this->guardAgainstDataLoss('polkurier_status_email');
        $this->addSql('DROP INDEX polkurier_shipment_status_changed ON polkurier_shipment');
        $this->addSql('DROP TABLE polkurier_status_email');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP customer_status_emails, DROP customer_status_emails_since');
    }
}
