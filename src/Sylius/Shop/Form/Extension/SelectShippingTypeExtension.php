<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Form\Extension;

use Polkurier\SyliusPlugin\Sylius\Shop\Validator\PickupPointChosen;
use Sylius\Bundle\CoreBundle\Form\Type\Checkout\SelectShippingType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GroupSequence;

/**
 * First validation layer of pickup points (ADR-0009, decision 9): adds the PickupPointChosen group to the
 * checkout shipping step form, so a point method without a valid point keeps the customer on the step with
 * the message next to the method (the Sylius controller answers 422) instead of failing at completion.
 *
 * Extends the core checkout form, which the shop form inherits; the groups configured by the store stay.
 *
 * @internal
 */
final class SelectShippingTypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [SelectShippingType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->addNormalizer('validation_groups', static fn (Options $options, mixed $groups): mixed => self::withPointGroup($groups));
    }

    /**
     * Appends the plugin's group to the groups in every form the option may take. A group sequence and
     * disabled validation (`false`) are left as configured.
     */
    private static function withPointGroup(mixed $groups): mixed
    {
        if (false === $groups || $groups instanceof GroupSequence) {
            return $groups;
        }
        if (\is_callable($groups)) {
            return static fn (FormInterface $form): mixed => self::withPointGroup($groups($form));
        }

        $groups = null === $groups ? ['Default'] : (array) $groups;
        if (!\in_array(PickupPointChosen::SHIPPING_STEP_GROUP, $groups, true)) {
            $groups[] = PickupPointChosen::SHIPPING_STEP_GROUP;
        }

        return $groups;
    }
}
