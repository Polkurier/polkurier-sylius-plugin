<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelDefaultAwareInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Resource\Model\ResourceInterface;

/**
 * Queries behind the "one default per channel" rule shared by the sender and parcel template
 * repositories (ADR-0011 D4, D5).
 *
 * Used by ChannelDefaultListener in the admin panel; the unique (channel, default marker) index is
 * the last line of defence, these methods keep the admin flows from ever reaching it.
 *
 * @template TRecord of ChannelDefaultAwareInterface
 *
 * @internal
 */
interface ChannelDefaultRepositoryInterface
{
    /**
     * The record flagged as default in the channel, or null when the channel has none.
     *
     * @return TRecord|null
     */
    public function findDefaultForChannel(ChannelInterface $channel): ?ChannelDefaultAwareInterface;

    /**
     * The record flagged as default in the channel with the given code, found in one query without
     * loading the channel first (read path of the shipment draft); null when the channel has none or
     * does not exist.
     *
     * @return TRecord|null
     */
    public function findDefaultForChannelCode(string $channelCode): ?ChannelDefaultAwareInterface;

    /**
     * Whether the channel has a default record.
     *
     * @param int|null $exceptId a record to ignore, e.g. the one being edited
     */
    public function hasDefaultInChannel(ChannelInterface $channel, ?int $exceptId = null): bool;

    /**
     * Makes the record the only default of its channel in one transaction.
     *
     * Runs two bulk UPDATEs inside EntityManager::wrapInTransaction(): the marker of every other
     * record of the channel is cleared first (the unique (channel, marker) index would reject two
     * markers at once), then the record's marker is set. Because both statements commit together a
     * failure never leaves the channel without a default, and two concurrent switches end with
     * exactly one default (the last committed wins). It must run after the record has been saved,
     * never in the resource controller's pre_* events, which fire outside the save transaction.
     *
     * The in-memory record is synchronised without leaving a dirty changeset. Other managed
     * records of the channel are not refreshed by the bulk UPDATE.
     *
     * Version contract (SEC-19): every record that loses the marker gets its optimistic-lock version
     * incremented, so an admin form of the old default opened before the switch is refused when saved
     * with changes; the promoted record keeps its version. A managed instance of the old default holds
     * the previous version afterwards and must be refreshed before it is flushed with changes.
     *
     * @param ChannelDefaultAwareInterface&ResourceInterface $record a persisted record (id and channel set)
     *
     * @throws \LogicException when the record is not persisted yet or has no channel
     */
    public function makeDefault(ChannelDefaultAwareInterface&ResourceInterface $record): void;

    /**
     * The first created record of the channel (lowest id), the successor of a deleted default.
     *
     * @return TRecord|null
     */
    public function findOldestInChannel(ChannelInterface $channel): ?ChannelDefaultAwareInterface;

    /**
     * All records of the channel in one query: the default first, then by name; used by the draft form.
     *
     * @return list<TRecord>
     */
    public function findByChannel(ChannelInterface $channel): array;

    /**
     * Query of the admin grid; fetches the channel in the same query (no query per row).
     */
    public function createListQueryBuilder(): QueryBuilder;
}
