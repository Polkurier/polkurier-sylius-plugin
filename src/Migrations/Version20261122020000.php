<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Adds cash on delivery to the shipment draft (ADR-0011 D6, D7, P7): the COD payout bank accounts of a
 * channel, the payment methods marked as cash on delivery per channel, and the COD and insurance
 * overrides of polkurier_shipment.
 *
 * Both new tables are removed with their channel (and the payment method) by ON DELETE CASCADE. The
 * unique (channel_id, default_marker) index allows one default account per channel (marker 1 or NULL,
 * MySQL allows many NULLs). Deleting a bank account sets polkurier_shipment.cod_bank_account_id to NULL
 * (the draft falls back to the channel default). The account number is stored in plain text (D7).
 * MySQL/MariaDB only (the base class aborts on other platforms); PostgreSQL is not supported (ADR-0019).
 *
 * @internal
 */
final class Version20261122020000 extends AbstractPluginMigration
{
    public function getDescription(): string
    {
        return 'Polkurier: add COD bank accounts, COD payment methods and the COD and insurance draft columns';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE polkurier_bank_account (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, name VARCHAR(64) NOT NULL, number VARCHAR(34) NOT NULL, default_marker TINYINT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_546FDFA772F5A1AA (channel_id), UNIQUE INDEX polkurier_bank_account_channel_default (channel_id, default_marker), UNIQUE INDEX polkurier_bank_account_channel_name (channel_id, name), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE polkurier_cod_payment_method (id INT AUTO_INCREMENT NOT NULL, channel_id INT NOT NULL, payment_method_id INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, INDEX IDX_73D44C3B72F5A1AA (channel_id), INDEX IDX_73D44C3B5AA1164F (payment_method_id), UNIQUE INDEX polkurier_cod_payment_method_channel_method (channel_id, payment_method_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE polkurier_bank_account ADD CONSTRAINT FK_546FDFA772F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_cod_payment_method ADD CONSTRAINT FK_73D44C3B72F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_cod_payment_method ADD CONSTRAINT FK_73D44C3B5AA1164F FOREIGN KEY (payment_method_id) REFERENCES sylius_payment_method (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE polkurier_shipment ADD cod_enabled TINYINT DEFAULT NULL, ADD cod_amount_minor INT DEFAULT NULL, ADD insurance_minor INT DEFAULT NULL, ADD cod_bank_account_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE polkurier_shipment ADD CONSTRAINT FK_11FDE3F8020FCB6 FOREIGN KEY (cod_bank_account_id) REFERENCES polkurier_bank_account (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_11FDE3F8020FCB6 ON polkurier_shipment (cod_bank_account_id)');
    }

    public function down(Schema $schema): void
    {
        $this->guardAgainstDataLoss('polkurier_bank_account', 'polkurier_cod_payment_method', 'polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP FOREIGN KEY FK_11FDE3F8020FCB6');
        $this->addSql('DROP INDEX IDX_11FDE3F8020FCB6 ON polkurier_shipment');
        $this->addSql('ALTER TABLE polkurier_shipment DROP cod_enabled, DROP cod_amount_minor, DROP insurance_minor, DROP cod_bank_account_id');
        $this->addSql('ALTER TABLE polkurier_cod_payment_method DROP FOREIGN KEY FK_73D44C3B5AA1164F');
        $this->addSql('ALTER TABLE polkurier_cod_payment_method DROP FOREIGN KEY FK_73D44C3B72F5A1AA');
        $this->addSql('ALTER TABLE polkurier_bank_account DROP FOREIGN KEY FK_546FDFA772F5A1AA');
        $this->addSql('DROP TABLE polkurier_cod_payment_method');
        $this->addSql('DROP TABLE polkurier_bank_account');
    }
}
