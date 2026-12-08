<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Hidden field carrying the Doctrine optimistic-lock version an admin edit form was opened with (SEC-07, SEC-19).
 *
 * Added as the "version" field by the admin form types of every editable plugin resource (ChannelSettingsType,
 * BankAccountType, SenderType, CoverAddressType, ShippingMethodMappingType, ShippingDefaultsType, ParcelTemplateType)
 * whose entity maps a `version="true"` column. The submitted value is written back to the entity, so Doctrine compares
 * it with the stored version on update and refuses a save based on values another administrator has changed meanwhile;
 * the Sylius resource controller turns that refusal into the resource's race_condition_error flash.
 *
 * An empty value reaches Doctrine as NULL, which matches no row, so a save with changes is refused like a stale one. A
 * crafted non-numeric or oversized value ends as the form error of the "invalid_message" option (the hidden field bubbles
 * it to the form), never as a TypeError in the entity setter (HTTP 500). The template must render the field explicitly:
 * the Sylius admin theme's form_end renders only the CSRF token.
 *
 * @internal
 */
final class OptimisticLockVersionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?int $version): string => null === $version ? '' : (string) $version,
            static function (?string $version): ?int {
                if (null === $version || '' === $version) {
                    return null;
                }
                if (1 !== preg_match('/^\d{1,10}$/', $version)) {
                    throw new TransformationFailedException('The optimistic-lock version must be a non-negative integer.');
                }

                return (int) $version;
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'required' => false,
            'invalid_message' => 'polkurier_sylius.form.stale',
        ]);
    }

    public function getParent(): string
    {
        return HiddenType::class;
    }
}
