<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Sylius\Bundle\GridBundle\Builder\Action\CreateAction;
use Sylius\Bundle\GridBundle\Builder\Action\UpdateAction;
use Sylius\Bundle\GridBundle\Builder\Field\DateTimeField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin list of Polkurier channel settings: channel, active environment and whether each profile
 * is complete. Never shows URLs, logins or tokens.
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.channel_settings.class%', name: self::NAME)]
final class ChannelSettingsGrid
{
    public const NAME = 'polkurier_sylius_admin_channel_settings';

    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder
            ->setRepositoryMethod('createListQueryBuilder')
            ->addOrderBy('channel', 'asc')
            ->withFields(
                TwigField::create('channel', '@PolkurierSyliusPlugin/admin/shared/grid/field/name_with_code.html.twig')
                    ->setLabel('sylius.ui.channel')
                    ->setSortable(true, 'channel.name'),
                TwigField::create('activeEnvironment', '@PolkurierSyliusPlugin/admin/channel_settings/grid/field/environment.html.twig')
                    ->setLabel('polkurier_sylius.ui.active_environment'),
                TwigField::create('sandboxComplete', '@SyliusAdmin/shared/grid/field/boolean.html.twig')
                    ->setPath('sandboxProfile.complete')
                    ->setLabel('polkurier_sylius.ui.sandbox_profile_complete'),
                TwigField::create('productionComplete', '@SyliusAdmin/shared/grid/field/boolean.html.twig')
                    ->setPath('productionProfile.complete')
                    ->setLabel('polkurier_sylius.ui.production_profile_complete'),
                DateTimeField::create('updatedAt')
                    ->setLabel('sylius.ui.updated_at'),
            )
            ->withMainActions(
                CreateAction::create(),
            )
            ->withItemActions(
                UpdateAction::create(),
            );
    }
}
