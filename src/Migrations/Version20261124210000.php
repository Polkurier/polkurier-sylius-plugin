<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration\AbstractPluginMigration;

/**
 * Drops the legacy one-parcel and street-correction columns of polkurier_shipment (ADR-0014 W5-D11).
 *
 * The draft store reads the parcel list from `parcels` (W5-D8) and the recipient override from `recipient_override`
 * (W3-D3); until this migration it fell back to the legacy columns while those were NULL. up() first copies such legacy
 * values into the JSON columns, with the same rules as the removed read fallback (all six parcel values present; a street
 * and a non-empty address fingerprint present), so no stored override is lost, then drops the ten columns. The copy only
 * fills JSON columns that are still NULL and is therefore idempotent; it does not touch `version` or `updated_at`.
 *
 * down() re-adds the ten columns as nullable and empty: the data stays in the JSON columns, which the restored code reads
 * first. Deploy the code together with this migration: the older code selects the dropped columns. MySQL/MariaDB only
 * (the base class aborts on other platforms).
 *
 * @internal
 */
final class Version20261124210000 extends AbstractPluginMigration
{
    private const TABLE = 'polkurier_shipment';

    public function getDescription(): string
    {
        return 'Polkurier: copy the legacy parcel and street columns of polkurier_shipment into the JSON columns and drop them';
    }

    public function up(Schema $schema): void
    {
        foreach (self::backfillStatements(self::TABLE) as $statement) {
            $this->addSql($statement);
        }
        $this->addSql('ALTER TABLE ' . self::TABLE . ' DROP parcel_length_cm, DROP parcel_width_cm, DROP parcel_height_cm,'
            . ' DROP parcel_weight_grams, DROP parcel_amount, DROP parcel_pack_type, DROP street, DROP house_number,'
            . ' DROP flat_number, DROP address_fingerprint');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ' . self::TABLE . ' ADD parcel_length_cm INT DEFAULT NULL, ADD parcel_width_cm INT DEFAULT NULL,'
            . ' ADD parcel_height_cm INT DEFAULT NULL, ADD parcel_weight_grams INT DEFAULT NULL, ADD parcel_amount INT DEFAULT NULL,'
            . ' ADD parcel_pack_type VARCHAR(16) DEFAULT NULL, ADD street VARCHAR(64) DEFAULT NULL, ADD house_number VARCHAR(16) DEFAULT NULL,'
            . ' ADD flat_number VARCHAR(16) DEFAULT NULL, ADD address_fingerprint VARCHAR(64) DEFAULT NULL');
    }

    /**
     * The two UPDATE statements that copy legacy values into the JSON columns, in the documents the draft store writes
     * (`{"v":1,"rows":[...]}` and `{"v":1,"street":{"street","house","flat"}}`).
     *
     * Public and parameterised by table so the integration test runs the exact SQL on a temporary copy of the table
     * instead of the shared schema.
     *
     * @param string $table trusted table name (a constant of this class or of the test), never user input
     *
     * @return list<string>
     */
    public static function backfillStatements(string $table): array
    {
        return [
            'UPDATE ' . $table . " SET parcels = JSON_OBJECT('v', 1, 'rows', JSON_ARRAY(JSON_OBJECT("
                . "'length_cm', parcel_length_cm, 'width_cm', parcel_width_cm, 'height_cm', parcel_height_cm,"
                . " 'weight_grams', parcel_weight_grams, 'amount', parcel_amount, 'type', parcel_pack_type)))"
                . ' WHERE parcels IS NULL AND parcel_length_cm IS NOT NULL AND parcel_width_cm IS NOT NULL'
                . ' AND parcel_height_cm IS NOT NULL AND parcel_weight_grams IS NOT NULL AND parcel_amount IS NOT NULL'
                . ' AND parcel_pack_type IS NOT NULL',
            'UPDATE ' . $table . " SET recipient_override = JSON_OBJECT('v', 1, 'street', JSON_OBJECT("
                . "'street', street, 'house', COALESCE(house_number, ''), 'flat', COALESCE(flat_number, ''))),"
                . ' recipient_fingerprint = address_fingerprint'
                . " WHERE recipient_override IS NULL AND street IS NOT NULL AND address_fingerprint IS NOT NULL AND address_fingerprint <> ''",
        ];
    }
}
