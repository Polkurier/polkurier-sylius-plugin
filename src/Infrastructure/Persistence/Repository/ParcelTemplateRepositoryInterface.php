<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

/**
 * Lookup of parcel templates per channel for the admin panel and the shipment draft (ADR-0011).
 *
 * @template T of ParcelTemplateInterface
 * @extends RepositoryInterface<T>
 * @extends ChannelDefaultRepositoryInterface<T>
 *
 * @internal
 */
interface ParcelTemplateRepositoryInterface extends RepositoryInterface, ChannelDefaultRepositoryInterface
{
}
