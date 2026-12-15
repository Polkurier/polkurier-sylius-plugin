<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\Connection;
use Polkurier\SyliusPlugin\Application\Port\LocalBankAccountVerifications;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * LocalBankAccountVerifications over the marker columns of `polkurier_bank_account` (ADR-0022 step 6).
 *
 * Infrastructure adapter on the DBAL connection, like the other plugin stores. It updates the three marker columns
 * with plain UPDATE statements instead of flushing the entity: the Doctrine optimistic lock version stays untouched,
 * so an admin editing the account in another tab is not refused by a bookkeeping write, and no unrelated pending
 * change of the unit of work is flushed from a verification step. Dates are kept in the application's time zone.
 * A failing write is logged (exception class and ids, never the number) and swallowed.
 *
 * @internal
 */
final class DoctrineLocalBankAccountVerifications implements LocalBankAccountVerifications
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function markVerified(int $bankAccountId, string $accountKey, ?int $statementVersion): void
    {
        try {
            $this->update([$bankAccountId], $accountKey, $statementVersion);
        } catch (\Throwable $exception) {
            $this->logger->warning('Polkurier bank account verification marker could not be stored.', [
                'exception_class' => get_debug_type($exception),
                'bank_account_id' => $bankAccountId,
            ]);
        }
    }

    public function markVerifiedByNumber(string $channelCode, string $canonicalNumber, string $accountKey, ?int $statementVersion): void
    {
        try {
            $wanted = WireFormat::polishBankAccount($canonicalNumber) ?? trim($canonicalNumber);
            $rows = $this->connection->fetchAllAssociative(
                'SELECT a.id, a.number FROM polkurier_bank_account a INNER JOIN sylius_channel c ON c.id = a.channel_id WHERE c.code = :channel',
                ['channel' => $channelCode],
            );

            $ids = [];
            foreach ($rows as $row) {
                $number = is_string($row['number']) ? $row['number'] : '';
                if ('' !== $wanted && is_int($row['id']) && (WireFormat::polishBankAccount($number) ?? trim($number)) === $wanted) {
                    $ids[] = $row['id'];
                }
            }

            if ([] !== $ids) {
                $this->update($ids, $accountKey, $statementVersion);
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Polkurier bank account verification marker could not be stored.', [
                'exception_class' => get_debug_type($exception),
                'channel' => $channelCode,
            ]);
        }
    }

    /**
     * @param list<int> $ids
     */
    private function update(array $ids, string $accountKey, ?int $statementVersion): void
    {
        $this->connection->executeStatement(
            'UPDATE polkurier_bank_account SET verified_at = ?, verified_account_key = ?, verified_statement_version = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            [$this->clock->now()->format(self::DATE_FORMAT), $accountKey, $statementVersion, ...$ids],
        );
    }
}
