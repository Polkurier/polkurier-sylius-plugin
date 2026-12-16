<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Order state rules: automatic "ship" of the Sylius shipment per channel (ADR-0034).
 *
 * - polkurier_channel_shipping_defaults.auto_ship_rule: when the plugin applies `sylius_shipment.ship` (M1): `created`,
 *   `in_transit` or `delivered`; NULL = never.
 * - auto_ship_since: when that rule was last changed (M8); only events from then on are acted upon, so turning the rule
 *   on never ships the backlog.
 * - auto_ship_email: whether the Sylius shipment confirmation e-mail goes out with the automatic ship (M3); on by default,
 *   like the "Ship" button of the admin panel. It has no effect while the rule is NULL.
 *
 * Nothing is backfilled: every channel keeps "never" until the admin picks a rule. The existing indexes on
 * polkurier_shipment (state, status_changed_at) serve the due query. down() drops the columns, guarded like the other
 * settings columns. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261215140000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: order state rules (channel auto ship rule, since date and e-mail flag)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults ADD auto_ship_rule VARCHAR(16) DEFAULT NULL,'
            . ' ADD auto_ship_since DATETIME DEFAULT NULL, ADD auto_ship_email TINYINT(1) DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_channel_shipping_defaults');
        $this->addSql('ALTER TABLE polkurier_channel_shipping_defaults DROP auto_ship_rule, DROP auto_ship_since, DROP auto_ship_email');
    }
}
