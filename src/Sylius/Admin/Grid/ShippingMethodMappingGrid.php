<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Sylius\Bundle\GridBundle\Builder\Action\CreateAction;
use Sylius\Bundle\GridBundle\Builder\Action\DeleteAction;
use Sylius\Bundle\GridBundle\Builder\Action\UpdateAction;
use Sylius\Bundle\GridBundle\Builder\Field\DateTimeField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\Filter\EntityFilter;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin list of shipping method mappings (ADR-0008, decision 11): channel, shipping method and the
 * Polkurier service (pickup point or courier) with its per-account status and the lifecycle flags of the method
 * (decisions 9 and 10), filterable by channel. Never calls the API: rows come from one query with
 * joins, the detached flags from one more, statuses from the stored snapshots. The create form picks
 * the channel itself (ADR-0010, decision 2).
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.shipping_method_mapping.class%', name: self::NAME)]
final class ShippingMethodMappingGrid
{
    public const NAME = 'polkurier_sylius_admin_shipping_method_mapping';

    /**
     * @param class-string $channelClass resource model class of Sylius channels, for the filter
     */
    public function __construct(private readonly string $channelClass)
    {
    }

    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder
            ->setRepositoryMethod('createListQueryBuilder')
            ->addOrderBy('channel', 'asc')
            ->withFields(
                TwigField::create('channel', '@PolkurierSyliusPlugin/admin/shared/grid/field/name_with_code.html.twig')
                    ->setLabel('sylius.ui.channel')
                    ->setSortable(true, 'channel.name'),
                TwigField::create('shippingMethod', '@PolkurierSyliusPlugin/admin/shared/grid/field/name_with_code.html.twig')
                    ->setLabel('sylius.ui.shipping_method')
                    ->setSortable(true, 'shippingMethod.code'),
                TwigField::create('service', '@PolkurierSyliusPlugin/admin/shipping_method_mapping/grid/field/service.html.twig')
                    ->setPath('.')
                    ->setLabel('polkurier_sylius.ui.polkurier_service')
                    ->setSortable(true, 'serviceName'),
                TwigField::create('status', '@PolkurierSyliusPlugin/admin/shipping_method_mapping/grid/field/status.html.twig')
                    ->setPath('.')
                    ->setLabel('polkurier_sylius.ui.mapping_status'),
                DateTimeField::create('updatedAt')
                    ->setLabel('sylius.ui.updated_at'),
            )
            ->withFilters(
                EntityFilter::create('channel', $this->channelClass, fields: ['channel.id'])
                    ->setLabel('sylius.ui.channel'),
            )
            ->withMainActions(
                CreateAction::create(),
            )
            ->withItemActions(
                UpdateAction::create(),
                DeleteAction::create(),
            );
    }
}
