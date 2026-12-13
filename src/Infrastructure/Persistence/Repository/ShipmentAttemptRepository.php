<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentAttemptInterface;
use Sylius\Bundle\ResourceBundle\Doctrine\ORM\EntityRepository;

/**
 * Doctrine repository of the read-only "polkurier_sylius.shipment_attempt" resource (ADR-0018 R9): the
 * list query of the operation log grid.
 *
 * @template T of PolkurierShipmentAttemptInterface
 * @implements ShipmentAttemptRepositoryInterface<T>
 *
 * @internal
 */
class ShipmentAttemptRepository extends EntityRepository implements ShipmentAttemptRepositoryInterface
{
    public function createListQueryBuilder(): QueryBuilder
    {
        // The joins hydrate a page; order and limit are decided by an id query on the attempt table alone
        // (ShipmentAttemptGridDataProvider), except for the channel and order-number filters, which keep this joined
        // query because the two-step form is slower there (measured, ADR-0018). Do not add joins to tiny tables
        // (sylius_locale, sylius_currency, sylius_avatar_image): MySQL 8.4 then picks a hash join for them and falls
        // back to a full scan with filesort of the whole attempt table on the joined page query.
        return $this->createQueryBuilder('o')
            ->addSelect(self::ALIAS_SHIPMENT, self::ALIAS_ORDER, self::ALIAS_CHANNEL, self::ALIAS_ADMIN_USER)
            ->leftJoin('o.shipment', self::ALIAS_SHIPMENT)
            ->leftJoin(self::ALIAS_SHIPMENT . '.order', self::ALIAS_ORDER)
            ->leftJoin(self::ALIAS_ORDER . '.channel', self::ALIAS_CHANNEL)
            ->leftJoin('o.adminUser', self::ALIAS_ADMIN_USER);
    }
}
