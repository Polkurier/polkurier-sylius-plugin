<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Lets a shipping method be mapped to a door-to-door courier service (ADR-0011 P8, amending ADR-0008
 * decision 12): polkurier_shipping_method_mapping.requires_point tells the shop checkout whether the
 * method needs a pickup point.
 *
 * Every existing row is a pickup point mapping (the form offered nothing else before), so the column
 * defaults to 1, which is also the fail-closed reading. down() deletes the courier mappings before
 * dropping the column: the code before P8 treats every mapping as a pickup point method and would
 * block checkout of those methods. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261122030000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add requires_point to shipping method mappings (courier services)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipping_method_mapping ADD requires_point TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipping_method_mapping');
        $this->addSql('DELETE FROM polkurier_shipping_method_mapping WHERE requires_point = 0');
        $this->addSql('ALTER TABLE polkurier_shipping_method_mapping DROP requires_point');
    }
}
