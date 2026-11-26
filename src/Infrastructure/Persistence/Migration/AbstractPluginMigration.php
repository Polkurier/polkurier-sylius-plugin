<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Migration;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Base class of every migration of the plugin (ADR-0019, D5 and D6).
 *
 * It lives outside `src/Migrations` on purpose: Doctrine's migration finder requires every class of that directory
 * and does not skip abstract ones, so an abstract base placed there would be treated as a version.
 *
 * It replaces Sylius's `AbstractMigration`, which silently skips a migration on a platform other than MySQL: here
 * both `up()` and `down()` abort with a message instead, because a skipped migration would still be recorded as
 * executed and leave a shop without the plugin tables. It also offers {@see self::guardAgainstDataLoss()} for the
 * `down()` methods that drop plugin tables or columns holding data.
 *
 * @internal
 */
abstract class AbstractPluginMigration extends AbstractMigration
{
    /** Name of the environment variable that lets a destructive `down()` run on tables that contain rows. */
    public const ALLOW_DESTRUCTIVE_DOWN_ENV = 'POLKURIER_ALLOW_DESTRUCTIVE_DOWN';

    /**
     * Aborts the upgrade unless the connection runs on MySQL or MariaDB.
     *
     * @param Schema $schema current schema (unused)
     */
    public function preUp(Schema $schema): void
    {
        $this->abortUnlessMySql();
    }

    /**
     * Aborts the downgrade unless the connection runs on MySQL or MariaDB.
     *
     * @param Schema $schema current schema (unused)
     */
    public function preDown(Schema $schema): void
    {
        $this->abortUnlessMySql();
    }

    /**
     * Aborts the migration when the table holds rows, so that a `down()` cannot silently destroy shop data.
     *
     * Setting {@see self::ALLOW_DESTRUCTIVE_DOWN_ENV} to `1` is the deliberate override. A table that does not exist
     * (a partly reverted schema) holds nothing and passes.
     *
     * @param string ...$tables trusted plugin table names (constants of the migration), never user input
     */
    protected function guardAgainstDataLoss(string ...$tables): void
    {
        if ($this->destructiveDownAllowed()) {
            return;
        }

        foreach ($tables as $table) {
            if (!$this->connection->createSchemaManager()->tablesExist([$table])) {
                continue;
            }

            $this->abortIf(
                false !== $this->connection->fetchOne(sprintf('SELECT 1 FROM `%s` LIMIT 1', $table)),
                sprintf(
                    'Table "%s" contains data and this down() migration would destroy it. Back the data up and set %s=1 to run the migration anyway.',
                    $table,
                    self::ALLOW_DESTRUCTIVE_DOWN_ENV,
                ),
            );
        }
    }

    private function abortUnlessMySql(): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'The Polkurier plugin supports MySQL and MariaDB only; this migration was aborted on another database platform.',
        );
    }

    private function destructiveDownAllowed(): bool
    {
        $value = $_SERVER[self::ALLOW_DESTRUCTIVE_DOWN_ENV] ?? $_ENV[self::ALLOW_DESTRUCTIVE_DOWN_ENV] ?? getenv(self::ALLOW_DESTRUCTIVE_DOWN_ENV);

        return '1' === $value;
    }
}
