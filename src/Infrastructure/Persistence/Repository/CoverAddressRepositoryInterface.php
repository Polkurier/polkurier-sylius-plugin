<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of label address templates per channel for the admin panel and the shipment draft (P11a).
 *
 * @template T of CoverAddressInterface
 * @extends RepositoryInterface<T>
 *
 * @internal
 */
interface CoverAddressRepositoryInterface extends RepositoryInterface
{
    /**
     * The template with this id when it belongs to the channel with this code, one query joined on the
     * channel; null when it is gone or belongs to another channel.
     *
     * @return T|null
     */
    public function findOneByIdAndChannelCode(int $id, string $channelCode): ?CoverAddressInterface;
}
