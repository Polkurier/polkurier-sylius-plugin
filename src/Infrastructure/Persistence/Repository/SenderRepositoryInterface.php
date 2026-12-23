<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of sender addresses per channel for the admin panel and the shipment draft (ADR-0011).
 *
 * @template T of SenderInterface
 * @extends RepositoryInterface<T>
 * @extends ChannelDefaultRepositoryInterface<T>
 *
 * @internal
 */
interface SenderRepositoryInterface extends RepositoryInterface, ChannelDefaultRepositoryInterface
{
    /**
     * The sender with this id when it belongs to the channel with this code, one query joined on the
     * channel; null when it is gone or belongs to another channel.
     *
     * @return T|null
     */
    public function findOneByIdAndChannelCode(int $id, string $channelCode): ?SenderInterface;

    /**
     * Records a drop-off point confirmation only while the sender still has the checked point.
     *
     * The carrier is asked outside any transaction, so the sender may be edited meanwhile; a single
     * conditional UPDATE makes sure a confirmation never lands on a point that was not checked
     * (ADR-0011 P10). Entities already loaded in the unit of work are not refreshed.
     *
     * It deliberately leaves the optimistic-lock version (SEC-19) untouched: it writes only the
     * confirmation columns, which the sender form never sends, and guards itself with its own
     * compare-and-set on the provider and point id. An edit form opened before the confirmation
     * therefore still saves, and keeps the confirmation unless it changes the point.
     *
     * @param int                $id          sender id
     * @param string             $provider    point network that was checked
     * @param string             $pointId     point id that was checked
     * @param string             $label       point name reported by the carrier
     * @param \DateTimeImmutable $confirmedAt moment of the confirmation
     * @param string             $scope       transport and environment of the check (PointConfirmationScope)
     *
     * @return bool false when the sender is gone or its point changed in the meantime
     */
    public function confirmPointIfUnchanged(int $id, string $provider, string $pointId, string $label, \DateTimeImmutable $confirmedAt, string $scope): bool;

    /**
     * Stores a drop-off point chosen on the map, already confirmed by the carrier, only while the sender is still
     * at the version the admin's page showed (ADR-0037 N4).
     *
     * Unlike confirmPointIfUnchanged() it changes fields the sender form edits (network and point id), so a single
     * conditional UPDATE also bumps the optimistic-lock version (SEC-19): an edit form opened before the choice then
     * fails with the usual conflict message instead of silently restoring the old point. Entities already loaded in
     * the unit of work are not refreshed.
     *
     * @param int                $id              sender id
     * @param int                $expectedVersion optimistic-lock version the admin's page showed
     * @param string             $provider        point network that was checked
     * @param string             $pointId         point id that was checked
     * @param string             $label           point name reported by the carrier
     * @param \DateTimeImmutable $confirmedAt     moment of the confirmation
     * @param string             $scope           transport and environment of the check (PointConfirmationScope)
     *
     * @return bool false when the sender is gone or was saved by someone else in the meantime
     */
    public function storeConfirmedPoint(int $id, int $expectedVersion, string $provider, string $pointId, string $label, \DateTimeImmutable $confirmedAt, string $scope): bool;
}
