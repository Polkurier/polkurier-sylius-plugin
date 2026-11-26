<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of COD payout bank accounts per channel for the admin panel and the shipment draft (P7).
 *
 * @template T of BankAccountInterface
 * @extends RepositoryInterface<T>
 * @extends ChannelDefaultRepositoryInterface<T>
 *
 * @internal
 */
interface BankAccountRepositoryInterface extends RepositoryInterface, ChannelDefaultRepositoryInterface
{
    /**
     * The account with this id when it belongs to the channel with this code, one query joined on the
     * channel; null when it is gone or belongs to another channel.
     *
     * @return T|null
     */
    public function findOneByIdAndChannelCode(int $id, string $channelCode): ?BankAccountInterface;
}
