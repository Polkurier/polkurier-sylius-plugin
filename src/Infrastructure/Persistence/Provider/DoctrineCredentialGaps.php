<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Application\Port\Result\CredentialGap;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * CredentialGaps read by one scalar DQL query over the mappings and the channel settings.
 *
 * Infrastructure adapter of the admin credentials warning (ADR-0008, change before R6): the mappings are
 * joined to their channel, shipping method and (LEFT JOIN) the channel settings, and the completeness of the
 * active profile is tested in SQL with the null checks of StoredApiProfile::isComplete(). Only identifiers,
 * the channel name and the active environment are selected; URL, login and token ciphertext never leave the
 * database. The entity classes come from the resource configuration parameters.
 *
 * @internal
 */
final class DoctrineCredentialGaps implements CredentialGaps
{
    /**
     * @param class-string $mappingClass  resolved `polkurier_sylius.model.shipping_method_mapping.class`
     * @param class-string $settingsClass resolved `polkurier_sylius.model.channel_settings.class`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $mappingClass,
        private readonly string $settingsClass,
    ) {
    }

    public function find(bool $usableOnly): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('mapping.id AS mappingId', 'method.id AS shippingMethodId', 'channel.code AS channelCode')
            ->addSelect('channel.name AS channelName', 'settings.id AS settingsId', 'settings.activeEnvironment AS environment')
            ->from($this->mappingClass, 'mapping')
            ->innerJoin('mapping.channel', 'channel')
            ->innerJoin('mapping.shippingMethod', 'method')
            ->leftJoin($this->settingsClass, 'settings', 'WITH', 'settings.channel = channel')
            ->where(implode(' OR ', [
                'settings.id IS NULL',
                '(settings.activeEnvironment = :sandbox AND (' . self::incomplete('settings.sandboxProfile') . '))',
                '(settings.activeEnvironment = :production AND (' . self::incomplete('settings.productionProfile') . '))',
            ]))
            ->setParameter('sandbox', ApiEnvironment::Sandbox->value)
            ->setParameter('production', ApiEnvironment::Production->value)
            ->orderBy('channel.name')
            ->addOrderBy('channel.id')
            ->addOrderBy('mapping.id');

        if ($usableOnly) {
            $builder
                ->andWhere('method.enabled = true')
                ->andWhere('method.archivedAt IS NULL')
                ->andWhere('channel.enabled = true')
                ->andWhere('channel MEMBER OF method.channels');
        }

        /** @var list<array{mappingId: int|string, shippingMethodId: int|string, channelCode: string|null, channelName: string|null, settingsId: int|string|null, environment: ApiEnvironment|string|null}> $rows */
        $rows = $builder->getQuery()->getScalarResult();

        $gaps = [];
        foreach ($rows as $row) {
            $code = (string) $row['channelCode'];
            $gaps[] = new CredentialGap(
                (int) $row['mappingId'],
                (int) $row['shippingMethodId'],
                $code,
                null !== $row['channelName'] && '' !== $row['channelName'] ? $row['channelName'] : $code,
                null === $row['settingsId'] ? null : (int) $row['settingsId'],
                self::environment($row['environment']),
            );
        }

        return $gaps;
    }

    private static function incomplete(string $profile): string
    {
        return sprintf('%1$s.apiUrl IS NULL OR %1$s.login IS NULL OR %1$s.encryptedToken IS NULL', $profile);
    }

    private static function environment(ApiEnvironment|string|null $value): ?ApiEnvironment
    {
        return $value instanceof ApiEnvironment ? $value : (null === $value ? null : ApiEnvironment::tryFrom($value));
    }
}
