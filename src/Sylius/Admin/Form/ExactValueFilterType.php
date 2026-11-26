<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter\ExactValueFilter;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Form of the "polkurier_exact" grid filter (ExactValueFilter): a single text value and no comparison choice, so
 * the admin can only look an identifier up, never search for a fragment. The block prefix of the stock string filter
 * keeps the Sylius admin rendering of text filters.
 *
 * @internal
 */
final class ExactValueFilterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('value', TextType::class, [
            'required' => false,
            'label' => 'sylius.ui.value',
            'attr' => ['maxlength' => ExactValueFilter::MAX_LENGTH],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null]);
    }

    public function getBlockPrefix(): string
    {
        return 'sylius_grid_filter_string';
    }
}
