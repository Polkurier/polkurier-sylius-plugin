<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the "polkurier_sylius.parcel_template" resource; the per-channel default queries
 * come from ChannelDefaultRepositoryTrait.
 *
 * @template T of ParcelTemplateInterface
 * @implements ParcelTemplateRepositoryInterface<T>
 *
 * @internal
 */
class ParcelTemplateRepository extends EntityRepository implements ParcelTemplateRepositoryInterface
{
    /** @use ChannelDefaultRepositoryTrait<T> */
    use ChannelDefaultRepositoryTrait;
}
