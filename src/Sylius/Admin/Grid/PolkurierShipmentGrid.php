<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\PolkurierShipmentInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\PolkurierShipmentRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter\ExactValueFilter;
use Sylius\Bundle\GridBundle\Builder\Action\Action;
use Sylius\Bundle\GridBundle\Builder\Field\DateTimeField;
use Sylius\Bundle\GridBundle\Builder\Field\StringField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\Filter\BooleanFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\DateFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\EntityFilter;
use Sylius\Bundle\GridBundle\Builder\Filter\Filter;
use Sylius\Bundle\GridBundle\Builder\Filter\SelectFilter;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin "Zlecenia" list (R9 S9, ADR-0018 D2): a read-only overview of the Polkurier shipments
 * (`polkurier_shipment`), newest first, to see which orders are drafts, created, unknown or cancelled.
 *
 * The field list is closed on purpose (ADR-0018 "Dostęp do danych"): order number (linking to the shipment page),
 * channel, environment, state, the Polkurier order number and waybills, the last status and its check times, the
 * simulation flag and the row dates. Recipient data, the frozen request snapshot and the account key are never
 * shown and not even read: the repository selects a partial object (PolkurierShipmentRepositoryInterface::
 * createListQueryBuilder()). Filters accept only technical values, because they end up in URLs: channel,
 * environment, state, status code, simulation, a date range and the exact Sylius order number or Polkurier order
 * number (ExactValueFilter, never a free-text search). There are no item actions; the only bulk action sends the
 * checked rows to the bulk page in "labels mode" (ADR-0028 K1, K14, K22; a plain GET form, see
 * templates/admin/polkurier_shipment/grid/bulk_action/polkurier_label_bundle.html.twig). The route exposes `index`
 * only (config/routes/admin.yaml).
 *
 * Collaborates with the operation log field templates (channel, order link) and ExactValueFilter, registered in
 * config/services/shipment_list.php and config/services/operation_log.php.
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.polkurier_shipment.class%', name: self::NAME)]
final class PolkurierShipmentGrid
{
    public const NAME = 'polkurier_sylius_admin_polkurier_shipment';

    public const BULK_ACTION = 'polkurier_label_bundle';

    public const BULK_TEMPLATE = '@PolkurierSyliusPlugin/admin/polkurier_shipment/grid/bulk_action/polkurier_label_bundle.html.twig';

    private const FIELD_TEMPLATES = '@PolkurierSyliusPlugin/admin/shipment_list/grid/field/';

    private const LOG_FIELD_TEMPLATES = '@PolkurierSyliusPlugin/admin/operation_log/grid/field/';

    private const LABELS = 'polkurier_sylius.ui.shipment_list.';

    private const ENVIRONMENT_PREFIX = 'polkurier_sylius.ui.environment_short.';

    private const STATE_PREFIX = 'polkurier_sylius.ui.shipment_list.state.';

    private const STATUS_PREFIX = 'polkurier_sylius.ui.shipment_submission.status.code.';

    private const STATES = [
        PolkurierShipmentInterface::STATE_DRAFT,
        PolkurierShipmentInterface::STATE_SUBMITTING,
        PolkurierShipmentInterface::STATE_CREATED,
        PolkurierShipmentInterface::STATE_UNKNOWN,
        PolkurierShipmentInterface::STATE_CANCELLING,
        PolkurierShipmentInterface::STATE_CANCEL_UNKNOWN,
        PolkurierShipmentInterface::STATE_CANCELLED,
    ];

    /**
     * @param class-string $channelClass resource model class of Sylius channels, for the channel filter
     */
    public function __construct(private readonly string $channelClass)
    {
    }

    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder
            ->setRepositoryMethod('createListQueryBuilder')
            // Only to-one joins: no fetch-join collection, no output walkers (ADR-0018 "Dostęp do danych").
            ->setDriverOption('pagination', ['fetch_join_collection' => false, 'use_output_walkers' => false])
            ->setLimits([25, 50, 100])
            // The primary key grows with the creation time, so "newest first" needs no filesort (created_at has no index).
            ->orderBy('id', 'desc')
            ->withFields(
                StringField::create('id')
                    ->setLabel(self::LABELS . 'id')
                    ->setSortable(true),
                DateTimeField::create('createdAt', 'Y-m-d H:i:s')
                    ->setLabel(self::LABELS . 'created_at'),
                TwigField::create('order', self::LOG_FIELD_TEMPLATES . 'order.html.twig')
                    ->setPath('.')
                    ->setLabel(self::LABELS . 'order'),
                TwigField::create('channel', self::LOG_FIELD_TEMPLATES . 'channel.html.twig')
                    ->setPath('.')
                    ->setLabel('sylius.ui.channel'),
                TwigField::create('environment', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'environment')
                    ->setOption('vars', ['prefix' => self::ENVIRONMENT_PREFIX, 'attribute' => 'environment']),
                TwigField::create('state', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'state_label')
                    ->setOption('vars', ['prefix' => self::STATE_PREFIX, 'attribute' => 'state']),
                TwigField::create('orderNumber', self::FIELD_TEMPLATES . 'polkurier_order.html.twig')
                    ->setLabel(self::LABELS . 'polkurier_order'),
                TwigField::create('waybills', self::FIELD_TEMPLATES . 'waybills.html.twig')
                    ->setLabel(self::LABELS . 'waybills'),
                TwigField::create('polkurierStatusCode', self::FIELD_TEMPLATES . 'code_label.html.twig')
                    ->setLabel(self::LABELS . 'status_code')
                    ->setOption('vars', ['prefix' => self::STATUS_PREFIX, 'attribute' => 'status']),
                DateTimeField::create('statusCheckedAt', 'Y-m-d H:i:s')
                    ->setLabel(self::LABELS . 'status_checked_at'),
                DateTimeField::create('statusNextCheckAt', 'Y-m-d H:i:s')
                    ->setLabel(self::LABELS . 'status_next_check_at'),
                TwigField::create('simulated', '@SyliusAdmin/shared/grid/field/boolean.html.twig')
                    ->setLabel(self::LABELS . 'simulated'),
                DateTimeField::create('updatedAt', 'Y-m-d H:i:s')
                    ->setLabel(self::LABELS . 'updated_at'),
            )
            ->addAction(
                Action::create(self::BULK_ACTION, self::BULK_ACTION)
                    ->setLabel('polkurier_sylius.ui.bulk_shipments.labels_action'),
                'bulk',
            )
            ->withFilters(
                EntityFilter::create('channel', $this->channelClass, fields: [PolkurierShipmentRepositoryInterface::ALIAS_CHANNEL . '.id'])
                    ->setLabel('sylius.ui.channel'),
                SelectFilter::create('environment', self::choices(array_column(ApiEnvironment::cases(), 'value'), self::ENVIRONMENT_PREFIX))
                    ->setLabel(self::LABELS . 'environment'),
                SelectFilter::create('state', self::choices(self::STATES, self::STATE_PREFIX))
                    ->setLabel(self::LABELS . 'state_label'),
                SelectFilter::create('polkurierStatusCode', self::choices(
                    array_filter(array_column(PolkurierOrderStatus::cases(), 'value'), static fn (string $code): bool => '' !== $code),
                    self::STATUS_PREFIX,
                ))
                    ->setLabel(self::LABELS . 'status_code'),
                BooleanFilter::create('simulated')
                    ->setLabel(self::LABELS . 'simulated'),
                DateFilter::create('createdAt')
                    ->setLabel(self::LABELS . 'created_at'),
                Filter::create('syliusOrderNumber', ExactValueFilter::TYPE)
                    ->setOptions(['field' => PolkurierShipmentRepositoryInterface::ALIAS_ORDER . '.number'])
                    ->setLabel(self::LABELS . 'order_number'),
                Filter::create('orderNumber', ExactValueFilter::TYPE)
                    ->setLabel(self::LABELS . 'polkurier_order'),
            );
    }

    /**
     * Filter choices of stored codes: translation key => stored value.
     *
     * @param iterable<string> $codes
     *
     * @return array<string, string>
     */
    private static function choices(iterable $codes, string $prefix): array
    {
        $choices = [];
        foreach ($codes as $code) {
            $choices[$prefix . $code] = $code;
        }

        return $choices;
    }
}
