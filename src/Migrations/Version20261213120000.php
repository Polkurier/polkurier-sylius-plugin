<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Keeps the reason of a create_order refusal so the admin can see it (ADR-0029).
 *
 * - polkurier_shipment_attempt.refusal_reason: the recognised RefusalReason code of a code-less refusal; a code, no text.
 * - polkurier_shipment.refusal_text: the cleaned API text (at most 300 characters) of the last refusal. It is
 *   recipient-class data (it can echo a postcode or a city), so retention anonymises it with the frozen request.
 *
 * Both columns are NULL-able without a default and nothing is backfilled: rows older than this migration simply have no
 * reason. down() drops the columns, guarded like the other plugin tables. MySQL/MariaDB only (the base class aborts
 * on other platforms).
 *
 * @internal
 */
final class Version20261213120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: refusal reason of a create_order refusal (attempt.refusal_reason, shipment.refusal_text)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_shipment_attempt ADD refusal_reason VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE polkurier_shipment ADD refusal_text VARCHAR(300) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_shipment_attempt');
        $this->guardAgainstDataLoss('polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP refusal_text');
        $this->addSql('ALTER TABLE polkurier_shipment_attempt DROP refusal_reason');
    }
}
