<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Local "payout account verified" marker of a COD bank account (ADR-0022 step 6).
 *
 * - polkurier_bank_account.verified_at: when the verification succeeded;
 * - polkurier_bank_account.verified_account_key: SHA-256 key of the Polkurier account it ran against (64 hex characters);
 * - polkurier_bank_account.verified_statement_version: statement version it was accepted under.
 *
 * All three are nullable without defaults, so existing accounts simply read as "not verified yet". down() drops the
 * columns without the data loss guard: the markers are informational, lose nothing but the "Verified" badge and are
 * recreated by verifying again, while the table itself keeps its rows. MySQL/MariaDB only (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261212120000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: local verification marker columns of polkurier_bank_account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_bank_account ADD verified_at DATETIME DEFAULT NULL, ADD verified_account_key VARCHAR(64) DEFAULT NULL, ADD verified_statement_version INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE polkurier_bank_account DROP verified_at, DROP verified_account_key, DROP verified_statement_version');
    }
}
