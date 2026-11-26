<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Connection\ConnectionTestReport;
use Polkurier\SyliusPlugin\Application\Connection\ConnectionTestStep;
use Polkurier\SyliusPlugin\Application\Connection\StoredConnectionCheck;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * ConnectionCheckStore over `polkurier_connection_check` (R9 S8, ADR-0018 D4/D6).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores. One row per (channel settings,
 * environment), upserted with INSERT ... ON DUPLICATE KEY UPDATE. Invalidation design: each row carries a SHA-256
 * fingerprint of the profile stored in polkurier_channel_settings (URL, login, encrypted token) at save time; last()
 * recomputes it from the current row and returns null on a mismatch, so changing credentials needs no hook in the
 * profile save path and a stale result can never be shown. Neither login nor token is stored. Dates are kept in the
 * application's time zone, as every other date the plugin writes.
 *
 * @internal
 */
final class DoctrineConnectionCheckStore implements ConnectionCheckStore
{
    private const TABLE = 'polkurier_connection_check';

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function save(ConnectionTestReport $report, ?string $host, \DateTimeImmutable $checkedAt): void
    {
        $settings = $this->settings($report->channelCode, $report->environment);
        if (null === $settings) {
            return;
        }

        $this->connection->executeStatement(
            'INSERT INTO ' . self::TABLE . ' (channel_settings_id, environment, successful, failed_step, error_category, configuration_problem,'
            . ' simulated, correlation_id, host, profile_fingerprint, checked_at)'
            . ' VALUES (:settings, :environment, :successful, :step, :category, :problem, :simulated, :correlation, :host, :fingerprint, :checkedAt)'
            . ' ON DUPLICATE KEY UPDATE successful = VALUES(successful), failed_step = VALUES(failed_step),'
            . ' error_category = VALUES(error_category), configuration_problem = VALUES(configuration_problem), simulated = VALUES(simulated),'
            . ' correlation_id = VALUES(correlation_id), host = VALUES(host), profile_fingerprint = VALUES(profile_fingerprint),'
            . ' checked_at = VALUES(checked_at)',
            [
                'settings' => $settings['id'],
                'environment' => $report->environment->value,
                'successful' => (int) $report->isSuccessful(),
                'step' => $report->failedStep?->value,
                'category' => $report->errorCategory?->value,
                'problem' => $report->configurationProblem?->value,
                'simulated' => (int) $report->simulated,
                'correlation' => $report->correlationId,
                'host' => $host,
                'fingerprint' => $settings['fingerprint'],
                'checkedAt' => $checkedAt->format(self::DATE_FORMAT),
            ],
        );
    }

    public function last(string $channelCode, ApiEnvironment $environment): ?StoredConnectionCheck
    {
        $settings = $this->settings($channelCode, $environment);
        if (null === $settings) {
            return null;
        }

        $row = $this->connection->fetchAssociative(
            'SELECT successful, failed_step, error_category, configuration_problem, simulated, correlation_id, host, profile_fingerprint, checked_at'
            . ' FROM ' . self::TABLE . ' WHERE channel_settings_id = :settings AND environment = :environment',
            ['settings' => $settings['id'], 'environment' => $environment->value],
        );
        if (false === $row || $row['profile_fingerprint'] !== $settings['fingerprint']) {
            return null;
        }

        $checkedAt = is_string($row['checked_at']) ? \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $row['checked_at']) : false;
        if (false === $checkedAt || !is_string($row['correlation_id'])) {
            return null;
        }

        return new StoredConnectionCheck(
            $channelCode,
            $environment,
            (bool) $row['successful'],
            is_string($row['failed_step']) ? ConnectionTestStep::tryFrom($row['failed_step']) : null,
            is_string($row['error_category']) ? ApiErrorCategory::tryFrom($row['error_category']) : null,
            is_string($row['configuration_problem']) ? ConfigurationProblem::tryFrom($row['configuration_problem']) : null,
            (bool) $row['simulated'],
            $row['correlation_id'],
            is_string($row['host']) ? $row['host'] : null,
            $checkedAt,
        );
    }

    /**
     * The settings row of the channel and the fingerprint of its profile for the environment.
     *
     * @return array{id: int, fingerprint: string}|null null when the channel has no saved settings
     */
    private function settings(string $channelCode, ApiEnvironment $environment): ?array
    {
        // The prefix comes from the enum, never from input.
        $prefix = $environment->value . '_';
        $row = $this->connection->fetchAssociative(
            'SELECT s.id, s.' . $prefix . 'api_url AS api_url, s.' . $prefix . 'login AS login, s.' . $prefix . 'token AS token'
            . ' FROM polkurier_channel_settings s INNER JOIN sylius_channel c ON c.id = s.channel_id WHERE c.code = :code',
            ['code' => $channelCode],
        );
        if (false === $row || !is_numeric($row['id'])) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'fingerprint' => hash('sha256', implode("\0", array_map(self::text(...), [$row['api_url'], $row['login'], $row['token']]))),
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
