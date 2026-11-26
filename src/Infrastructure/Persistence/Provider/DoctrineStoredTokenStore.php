<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Port\Result\StoredToken;
use Polkurier\SyliusPlugin\Application\Port\StoredTokenStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * StoredTokenStore over the channel settings table: one scalar DQL read, plain DBAL updates for the rewrite.
 *
 * Infrastructure adapter of the key rotation and the token readability check (R10 S7). Reads only the settings id,
 * the channel code and the two token columns, never the URL or login. The rewrite runs in one DBAL transaction (a
 * savepoint when one is already open), selects the rows FOR UPDATE and updates each token with a compare-and-swap on
 * the old ciphertext; the entities are bypassed on purpose, so the change logger and `updated_at` are not touched by a
 * re-encryption that does not change any credential. Table and column names come from the ORM metadata of the
 * configured settings class.
 *
 * @internal
 */
final class DoctrineStoredTokenStore implements StoredTokenStore
{
    private const PROFILES = [
        'sandboxProfile' => ApiEnvironment::Sandbox,
        'productionProfile' => ApiEnvironment::Production,
    ];

    /**
     * @param class-string $settingsClass resolved `polkurier_sylius.model.channel_settings.class`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $settingsClass,
    ) {
    }

    public function all(): array
    {
        return $this->read(false);
    }

    public function rewriteAll(\Closure $reencrypt): int
    {
        $connection = $this->entityManager->getConnection();
        $metadata = $this->entityManager->getClassMetadata($this->settingsClass);
        $table = $metadata->getTableName();
        $idColumn = $metadata->getSingleIdentifierColumnName();

        return $connection->transactional(function () use ($connection, $metadata, $table, $idColumn, $reencrypt): int {
            $rewritten = 0;
            foreach ($this->read(true) as $token) {
                $column = $metadata->getColumnName(array_search($token->environment, self::PROFILES, true) . '.encryptedToken');
                $newCipherText = $reencrypt($token);
                $changed = $connection->update(
                    $table,
                    [$column => $newCipherText],
                    [$idColumn => $token->settingsId, $column => $token->cipherText],
                );
                if (1 !== (int) $changed) {
                    throw new \RuntimeException('A stored token changed during the re-encryption; nothing was changed.');
                }
                ++$rewritten;
            }

            return $rewritten;
        });
    }

    /**
     * @return list<StoredToken>
     */
    private function read(bool $lock): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('settings.id AS settingsId', 'channel.code AS channelCode')
            ->addSelect('settings.sandboxProfile.encryptedToken AS sandboxProfile', 'settings.productionProfile.encryptedToken AS productionProfile')
            ->from($this->settingsClass, 'settings')
            ->innerJoin('settings.channel', 'channel')
            ->where('settings.sandboxProfile.encryptedToken IS NOT NULL OR settings.productionProfile.encryptedToken IS NOT NULL')
            ->orderBy('channel.code')
            ->addOrderBy('settings.id')
            ->getQuery();
        if ($lock) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        /** @var list<array{settingsId: int|string, channelCode: string|null, sandboxProfile: string|null, productionProfile: string|null}> $rows */
        $rows = $query->getScalarResult();

        $tokens = [];
        foreach ($rows as $row) {
            foreach (self::PROFILES as $field => $environment) {
                $cipherText = $row[$field];
                if (null === $cipherText || '' === $cipherText) {
                    continue;
                }
                $tokens[] = new StoredToken((int) $row['settingsId'], (string) $row['channelCode'], $environment, $cipherText);
            }
        }

        return $tokens;
    }
}
