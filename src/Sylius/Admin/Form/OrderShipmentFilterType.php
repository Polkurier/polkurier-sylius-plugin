<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Application\OrderList\OrderListFilterValue;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Form of the "Polkurier" filter of the Sylius admin order list (OrderShipmentFilter, ADR-0038): one optional choice of
 * OrderListFilterValue, "all" by default. The block prefix of the stock select filter keeps the Sylius admin rendering.
 * The form does not guard the query: the filter reads the raw request value and whitelists it itself.
 *
 * @internal
 */
final class OrderShipmentFilterType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $choices = [];
        foreach (OrderListFilterValue::cases() as $case) {
            $choices[$case->label()] = $case->value;
        }

        $resolver->setDefaults([
            'choices' => $choices,
            'placeholder' => 'sylius.ui.all',
            'required' => false,
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'sylius_grid_filter_select';
    }
}
