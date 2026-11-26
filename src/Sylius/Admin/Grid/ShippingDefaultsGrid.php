<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Sylius\Bundle\GridBundle\Builder\Action\CreateAction;
use Sylius\Bundle\GridBundle\Builder\Action\DeleteAction;
use Sylius\Bundle\GridBundle\Builder\Action\UpdateAction;
use Sylius\Bundle\GridBundle\Builder\Field\StringField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\Filter\EntityFilter;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin list of per-channel shipping defaults (slice P9): channel, weight unit, description template
 * and the default insurance, filterable by channel. Rows come from the repository's list query with
 * the channel joined, so the list has no query per row (Pagerfanta adds only its count query).
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.shipping_defaults.class%', name: self::NAME)]
final class ShippingDefaultsGrid
{
    public const NAME = 'polkurier_sylius_admin_shipping_defaults';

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
                TwigField::create('weightUnit', '@PolkurierSyliusPlugin/admin/shipping_defaults/grid/field/weight_unit.html.twig')
                    ->setLabel('polkurier_sylius.ui.weight_unit'),
                StringField::create('descriptionTemplate')
                    ->setLabel('polkurier_sylius.ui.description_template'),
                TwigField::create('insurance', '@PolkurierSyliusPlugin/admin/shipping_defaults/grid/field/insurance.html.twig')
                    ->setPath('.')
                    ->setLabel('polkurier_sylius.ui.insurance'),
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
