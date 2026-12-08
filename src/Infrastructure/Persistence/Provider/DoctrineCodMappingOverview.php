<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Doctrine\ORM\EntityManagerInterface;
use Polkurier\SyliusPlugin\Application\Doctor\CodMappingOverview;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethodInterface;

/**
 * CodMappingOverview read with one grouped query over the cash on delivery mappings and their channels.
 *
 * Infrastructure adapter of the diagnostics: counts the mappings per channel code and passes on nothing else.
 *
 * @internal
 */
final class DoctrineCodMappingOverview implements CodMappingOverview
{
    /**
     * @param class-string<CodPaymentMethodInterface> $mappingClass resolved `polkurier_sylius.model.cod_payment_method.class`
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $mappingClass,
    ) {
    }

    public function countByChannel(): array
    {
        /** @var list<array{code: string, total: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('channel.code AS code', 'COUNT(mapping.id) AS total')
            ->from($this->mappingClass, 'mapping')
            ->innerJoin('mapping.channel', 'channel')
            ->groupBy('channel.code')
            ->orderBy('channel.code')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['code']] = (int) $row['total'];
        }

        return $counts;
    }
}
