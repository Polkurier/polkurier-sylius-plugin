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
 * Admin list of per-channel parcel templates (slice P3): name, channel, shipment and pack type,
 * dimensions in centimetres, weight in kilograms (stored in grams) and the default marker, filterable
 * by channel. Rows come from the repository's list query with the channel joined (one query); the
 * enum and unit formatting happens in small Twig field templates.
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.parcel_template.class%', name: self::NAME)]
final class ParcelTemplateGrid
{
    public const NAME = 'polkurier_sylius_admin_parcel_template';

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
            ->addOrderBy('name', 'asc')
            ->withFields(
                StringField::create('name')
                    ->setLabel('sylius.ui.name')
                    ->setSortable(true),
                TwigField::create('channel', '@PolkurierSyliusPlugin/admin/shared/grid/field/name_with_code.html.twig')
                    ->setLabel('sylius.ui.channel')
                    ->setSortable(true, 'channel.name'),
                TwigField::create('shipmentType', '@PolkurierSyliusPlugin/admin/parcel_template/grid/field/shipment_type.html.twig')
                    ->setLabel('polkurier_sylius.ui.shipment_type')
                    ->setSortable(true),
                TwigField::create('packType', '@PolkurierSyliusPlugin/admin/parcel_template/grid/field/pack_type.html.twig')
                    ->setLabel('polkurier_sylius.ui.pack_type')
                    ->setSortable(true),
                TwigField::create('dimensions', '@PolkurierSyliusPlugin/admin/parcel_template/grid/field/dimensions.html.twig')
                    ->setPath('.')
                    ->setLabel('polkurier_sylius.ui.dimensions'),
                TwigField::create('weightGrams', '@PolkurierSyliusPlugin/admin/shared/grid/field/weight_kg.html.twig')
                    ->setLabel('polkurier_sylius.ui.weight_kg')
                    ->setSortable(true),
                TwigField::create('default', '@SyliusAdmin/shared/grid/field/boolean.html.twig')
                    ->setLabel('polkurier_sylius.ui.default'),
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
