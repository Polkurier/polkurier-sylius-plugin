<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelDefaultAwareInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;

/**
 * Doctrine implementation of ChannelDefaultRepositoryInterface for repositories of entities that
 * have a `channel` association and a nullable `defaultMarker` field (sender, parcel template).
 *
 * Keeps the queries in one place; the using class must extend the Sylius EntityRepository.
 *
 * @template TRecord of ChannelDefaultAwareInterface
 *
 * @internal
 */
trait ChannelDefaultRepositoryTrait
{
    /**
     * @return TRecord|null
     */
    public function findDefaultForChannel(ChannelInterface $channel): ?ChannelDefaultAwareInterface
    {
        /** @var TRecord|null $default */
        $default = $this->createQueryBuilder('o')
            ->andWhere('o.channel = :channel')
            ->andWhere('o.defaultMarker = true')
            ->setParameter('channel', $channel)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $default;
    }

    /**
     * @return TRecord|null
     */
    public function findDefaultForChannelCode(string $channelCode): ?ChannelDefaultAwareInterface
    {
        /** @var TRecord|null $default */
        $default = $this->createQueryBuilder('o')
            ->innerJoin('o.channel', 'channel')
            ->andWhere('channel.code = :channelCode')
            ->andWhere('o.defaultMarker = true')
            ->setParameter('channelCode', $channelCode)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $default;
    }

    public function hasDefaultInChannel(ChannelInterface $channel, ?int $exceptId = null): bool
    {
        $builder = $this->createQueryBuilder('o')
            ->select('1')
            ->andWhere('o.channel = :channel')
            ->andWhere('o.defaultMarker = true')
            ->setParameter('channel', $channel)
            ->setMaxResults(1);
        if (null !== $exceptId) {
            $builder->andWhere('o.id != :exceptId')->setParameter('exceptId', $exceptId);
        }

        return [] !== $builder->getQuery()->getArrayResult();
    }

    /**
     * The in-memory record is synchronised with setDefault(true) plus UnitOfWork::setOriginalEntityProperty()
     * instead of refresh(): refresh() would discard unrelated unsaved changes and cost an extra SELECT,
     * while the original-data fix tells the UnitOfWork that the marker already equals the stored value,
     * so the next flush finds no changeset (and writes no second marker).
     *
     * Only the first UPDATE bumps the optimistic-lock version (SEC-19): the record losing the marker has changed
     * without any form being saved, and an edit form opened before the switch still shows "default" ticked, so saving
     * it with changes is refused instead of taking the default back. The promoted record keeps its version: its form
     * was just saved (or it is the successor of a deleted default) and its next edit must not be reported as stale.
     * Known limitation: a stale form of the old default saved with no other change produces no changeset, so Doctrine
     * does not compare the version and that save still takes the default back.
     */
    public function makeDefault(ChannelDefaultAwareInterface&ResourceInterface $record): void
    {
        $id = $record->getId();
        $channel = $record->getChannel();
        if (null === $id || null === $channel) {
            throw new \LogicException('Only a persisted record with a channel can become the channel default.');
        }

        $entityManager = $this->getEntityManager();
        $entityManager->wrapInTransaction(function () use ($entityManager, $channel, $id): void {
            $entityManager->createQueryBuilder()
                ->update($this->getEntityName(), 'o')
                ->set('o.defaultMarker', 'NULL')
                // The previous default changes as if saved (SEC-19): its version moves on, so an edit form opened
                // before the switch, still showing "default" ticked, cannot take the default back on save.
                ->set('o.version', 'o.version + 1')
                ->andWhere('o.channel = :channel')
                ->andWhere('o.id != :id')
                ->andWhere('o.defaultMarker IS NOT NULL')
                ->setParameter('channel', $channel)
                ->setParameter('id', $id)
                ->getQuery()
                ->execute();
            $entityManager->createQueryBuilder()
                ->update($this->getEntityName(), 'o')
                ->set('o.defaultMarker', ':marker')
                ->andWhere('o.id = :id')
                ->setParameter('marker', true)
                ->setParameter('id', $id)
                ->getQuery()
                ->execute();
        });

        $record->setDefault(true);
        $entityManager->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($record), 'defaultMarker', true);
    }

    /**
     * @return TRecord|null
     */
    public function findOldestInChannel(ChannelInterface $channel): ?ChannelDefaultAwareInterface
    {
        /** @var TRecord|null $oldest */
        $oldest = $this->createQueryBuilder('o')
            ->andWhere('o.channel = :channel')
            ->setParameter('channel', $channel)
            ->orderBy('o.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $oldest;
    }

    /**
     * Query of the admin grid; fetches the channel in the same query (no query per row).
     */
    public function createListQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('o')
            ->addSelect('channel')
            ->innerJoin('o.channel', 'channel');
    }

    /**
     * @return list<TRecord>
     */
    public function findByChannel(ChannelInterface $channel): array
    {
        /** @var list<TRecord> $records */
        $records = $this->createQueryBuilder('o')
            ->andWhere('o.channel = :channel')
            ->setParameter('channel', $channel)
            ->addOrderBy('o.defaultMarker', 'DESC')
            ->addOrderBy('o.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $records;
    }
}
