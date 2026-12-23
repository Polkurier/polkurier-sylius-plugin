<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter;

use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Application\OrderList\OrderListFilterValue;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;
use Psr\Clock\ClockInterface;
use Sylius\Bundle\GridBundle\Doctrine\ORM\DataSource;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Grid\Data\DataSourceInterface;
use Sylius\Component\Grid\Filtering\FilterInterface;

/**
 * Sylius Grid filter type "polkurier_order_shipment": the "Polkurier" filter of the Sylius admin order list (ADR-0038).
 *
 * The Sylius order has no association to the plugin's rows, and a join in the grid query would multiply its rows and
 * clash with pagination and with a shop's own grid query (the reason ADR-0026 deferred this filter). So the filter adds
 * exactly one predicate to the WHERE clause, a correlated EXISTS / NOT EXISTS (for "to send" together with the order's
 * own state), walking from `polkurier_shipment` through
 * its shipment to the order; the SELECT, the joins, the sorting and the repository method of the grid stay untouched,
 * and nothing is added while no value is chosen.
 *
 * The value comes raw from the request (the grid does not validate the filter form), so only an OrderListFilterValue
 * case is applied and everything else is ignored; the query receives the plugin's own constants as bound parameters.
 * Aliases and parameters carry a `pk_` / `polkurier_` prefix to stay clear of the grid's and the shop's own. A data
 * source other than Doctrine ORM, or a root entity other than a Sylius order, leaves the list unfiltered.
 *
 * The rules match OrderListTarget, behind the quick action's icon (the "to send" rule is checked against it by
 * OrderListFilterTest). Registered in config/services/order_list_ui.php with OrderShipmentFilterType.
 *
 * @internal
 */
final class OrderShipmentFilter implements FilterInterface
{
    public const TYPE = 'polkurier_order_shipment';

    /** States of a row that holds a Polkurier order that may still be live (all but `draft` and `cancelled`). */
    private const LIVE_STATES = [
        ShipmentRecord::STATE_SUBMITTING,
        ShipmentRecord::STATE_CREATED,
        ShipmentRecord::STATE_UNKNOWN,
        ShipmentRecord::STATE_CANCELLING,
        ShipmentRecord::STATE_CANCEL_UNKNOWN,
    ];

    /** Carrier statuses of a created order that need the admin: cancelled by Polkurier, delivery problem, return. */
    private const ATTENTION_STATUSES = ['A', 'W', 'Z'];

    private const STATUS_CANCELLED = 'A';

    private const STATUS_DELIVERED = 'D';

    /**
     * @param class-string $shipmentClass the Polkurier shipment entity (`%polkurier_sylius.model.polkurier_shipment.class%`)
     * @param class-string $mappingClass  the shipping method mapping entity (`%polkurier_sylius.model.shipping_method_mapping.class%`)
     */
    public function __construct(
        private readonly string $shipmentClass,
        private readonly string $mappingClass,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Restricts the order list to the orders matching the chosen value.
     *
     * @param mixed                $data    the raw request value: a string or `['value' => string]`; anything that is not an
     *                                      OrderListFilterValue case leaves the list unfiltered
     * @param array<string, mixed> $options not used
     */
    public function apply(DataSourceInterface $dataSource, string $name, $data, array $options): void
    {
        $value = OrderListFilterValue::fromRequest($data);
        if (null === $value || !$dataSource instanceof DataSource) {
            return;
        }

        $queryBuilder = $dataSource->getQueryBuilder();
        $order = $this->orderAlias($queryBuilder);
        if (null === $order) {
            return;
        }

        if (OrderListFilterValue::ToSend === $value &&
            !$queryBuilder->getEntityManager()->getClassMetadata($queryBuilder->getRootEntities()[0])->hasAssociation('shipments')) {
            return; // an order entity without shipments cannot be "to send"; degrade instead of failing the list
        }

        $expr = $queryBuilder->expr();
        $predicate = match ($value) {
            // The order state outside the subquery lets the database skip most orders before correlating (measured, ADR-0038).
            OrderListFilterValue::ToSend => $expr->andX(
                sprintf('%s.state = :polkurier_order_new', $order),
                $expr->exists($this->toSend($queryBuilder, $order)),
            ),
            OrderListFilterValue::None => $expr->not($expr->exists($this->rows($queryBuilder, $order, 'pk_p.state IN (:polkurier_live)'))),
            OrderListFilterValue::Created => $expr->exists($this->rows(
                $queryBuilder,
                $order,
                'pk_p.state = :polkurier_created AND (pk_p.polkurierStatusCode IS NULL OR pk_p.polkurierStatusCode <> :polkurier_status_cancelled)',
            )),
            OrderListFilterValue::Delivered => $expr->exists($this->rows(
                $queryBuilder,
                $order,
                'pk_p.state = :polkurier_created AND pk_p.polkurierStatusCode = :polkurier_status_delivered',
            )),
            OrderListFilterValue::Attention => $expr->exists($this->rows(
                $queryBuilder,
                $order,
                'pk_p.state IN (:polkurier_uncertain)'
                . ' OR (pk_p.state = :polkurier_submitting AND (pk_p.submittedAt IS NULL OR pk_p.submittedAt < :polkurier_stale_before))'
                . ' OR (pk_p.state = :polkurier_cancelling AND (pk_p.cancelRequestedAt IS NULL OR pk_p.cancelRequestedAt < :polkurier_stale_before))'
                . ' OR (pk_p.state = :polkurier_created AND pk_p.polkurierStatusCode IN (:polkurier_status_attention))',
            )),
        };

        $queryBuilder->andWhere($predicate);
        $this->bind($queryBuilder, $value);
    }

    /** The root alias of the grid query when its root entity is a Sylius order, otherwise null. */
    private function orderAlias(QueryBuilder $queryBuilder): ?string
    {
        $entities = $queryBuilder->getRootEntities();
        $aliases = $queryBuilder->getRootAliases();
        if (!isset($entities[0], $aliases[0]) || !is_a($entities[0], OrderInterface::class, true)) {
            return null;
        }

        return $aliases[0];
    }

    /** DQL of the Polkurier rows of the order's shipments that match a condition on `pk_p`. */
    private function rows(QueryBuilder $queryBuilder, string $order, string $condition): string
    {
        return $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from($this->shipmentClass, 'pk_p')
            ->innerJoin('pk_p.shipment', 'pk_s')
            ->where(sprintf('pk_s.order = %s', $order))
            ->andWhere($condition)
            ->getDQL();
    }

    /**
     * DQL of the order's shipments waiting for their first order, the rule of OrderListTarget::$toSend: a new order and
     * a ready shipment, no row past the draft (neither the active one nor a live detached one), and either a draft row
     * or a method mapped to a Polkurier service in the order's channel.
     */
    private function toSend(QueryBuilder $queryBuilder, string $order): string
    {
        $em = $queryBuilder->getEntityManager();
        $orderClass = $queryBuilder->getRootEntities()[0];
        $shipmentClass = $em->getClassMetadata($orderClass)->getAssociationTargetClass('shipments');

        $blocking = $em->createQueryBuilder()
            ->select('1')
            ->from($this->shipmentClass, 'pk_b')
            ->where('pk_b.shipment = pk_s')
            ->andWhere('(pk_b.activeMarker = true AND pk_b.state <> :polkurier_draft) OR (pk_b.activeMarker IS NULL AND pk_b.state <> :polkurier_cancelled)')
            ->getDQL();
        $draft = $em->createQueryBuilder()
            ->select('1')
            ->from($this->shipmentClass, 'pk_d')
            ->where('pk_d.shipment = pk_s')
            ->andWhere('pk_d.activeMarker = true')
            ->getDQL();
        $mapped = $em->createQueryBuilder()
            ->select('1')
            ->from($this->mappingClass, 'pk_m')
            ->where(sprintf('pk_m.channel = %s.channel', $order))
            ->andWhere('pk_m.shippingMethod = pk_s.method')
            ->andWhere('pk_m.serviceCode IS NOT NULL')
            ->andWhere("pk_m.serviceCode <> ''")
            ->getDQL();

        return $em->createQueryBuilder()
            ->select('1')
            ->from($shipmentClass, 'pk_s')
            ->where(sprintf('pk_s.order = %s', $order))
            ->andWhere('pk_s.state = :polkurier_shipment_ready')
            ->andWhere(sprintf('NOT EXISTS (%s)', $blocking))
            ->andWhere(sprintf('EXISTS (%s) OR EXISTS (%s)', $draft, $mapped))
            ->getDQL();
    }

    private function bind(QueryBuilder $queryBuilder, OrderListFilterValue $value): void
    {
        $parameters = match ($value) {
            OrderListFilterValue::ToSend => [
                'polkurier_draft' => PolkurierShipmentInterface::STATE_DRAFT,
                'polkurier_cancelled' => PolkurierShipmentInterface::STATE_CANCELLED,
                'polkurier_order_new' => 'new',
                'polkurier_shipment_ready' => 'ready',
            ],
            OrderListFilterValue::None => ['polkurier_live' => self::LIVE_STATES],
            OrderListFilterValue::Created => [
                'polkurier_created' => ShipmentRecord::STATE_CREATED,
                'polkurier_status_cancelled' => self::STATUS_CANCELLED,
            ],
            OrderListFilterValue::Delivered => [
                'polkurier_created' => ShipmentRecord::STATE_CREATED,
                'polkurier_status_delivered' => self::STATUS_DELIVERED,
            ],
            OrderListFilterValue::Attention => [
                'polkurier_uncertain' => [ShipmentRecord::STATE_UNKNOWN, ShipmentRecord::STATE_CANCEL_UNKNOWN],
                'polkurier_submitting' => ShipmentRecord::STATE_SUBMITTING,
                'polkurier_cancelling' => ShipmentRecord::STATE_CANCELLING,
                'polkurier_created' => ShipmentRecord::STATE_CREATED,
                'polkurier_status_attention' => self::ATTENTION_STATUSES,
                'polkurier_stale_before' => $this->clock->now()->modify(sprintf('-%d seconds', ShipmentRecord::STALE_AFTER_SECONDS)),
            ],
        };

        foreach ($parameters as $key => $parameter) {
            if ($parameter instanceof \DateTimeImmutable) {
                $queryBuilder->setParameter($key, $parameter, 'datetime_immutable');

                continue;
            }
            $queryBuilder->setParameter($key, $parameter);
        }
    }
}
