<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Sylius\Bundle\GridBundle\Builder\Action\CreateAction;
use Sylius\Bundle\GridBundle\Builder\Action\DeleteAction;
use Sylius\Bundle\GridBundle\Builder\Field\DateTimeField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\Filter\EntityFilter;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin list of the payment methods marked as cash on delivery (ADR-0011, decision 6): channel,
 * payment method with its code and the gateway factory (so the admin sees which "offline" methods
 * are marked), filterable by channel. Rows come from one query with the channel and payment method
 * joined. There is no update action: a mapping is only added or removed.
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.cod_payment_method.class%', name: self::NAME)]
final class CodPaymentMethodGrid
{
    public const NAME = 'polkurier_sylius_admin_cod_payment_method';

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
                TwigField::create('paymentMethod', '@PolkurierSyliusPlugin/admin/shared/grid/field/name_with_code.html.twig')
                    ->setLabel('sylius.ui.payment_method')
                    ->setSortable(true, 'paymentMethod.code'),
                TwigField::create('gateway', '@PolkurierSyliusPlugin/admin/cod_payment_method/grid/field/gateway.html.twig')
                    ->setPath('.')
                    ->setLabel('polkurier_sylius.ui.gateway'),
                DateTimeField::create('createdAt')
                    ->setLabel('sylius.ui.created_at'),
            )
            ->withFilters(
                EntityFilter::create('channel', $this->channelClass, fields: ['channel.id'])
                    ->setLabel('sylius.ui.channel'),
            )
            ->withMainActions(
                CreateAction::create(),
            )
            ->withItemActions(
                DeleteAction::create(),
            );
    }
}
