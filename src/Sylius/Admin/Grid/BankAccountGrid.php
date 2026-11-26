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
 * Admin list of per-channel COD payout bank accounts (slice P7): name, channel, the masked number
 * and the default marker, filterable by channel. The full number is never rendered in the list
 * (ADR-0011 D7); it is visible only on the edit form. Rows come from the repository's list query
 * with the channel joined, so the list costs one query.
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.bank_account.class%', name: self::NAME)]
final class BankAccountGrid
{
    public const NAME = 'polkurier_sylius_admin_bank_account';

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
                TwigField::create('number', '@PolkurierSyliusPlugin/admin/bank_account/grid/field/number.html.twig')
                    ->setLabel('polkurier_sylius.ui.bank_account_number'),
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
