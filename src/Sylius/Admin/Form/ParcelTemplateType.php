<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\DataTransformer\KilogramsToGramsTransformer;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidParcelTemplate;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.parcel_template" resource (ADR-0011, decision 5): a named
 * parcel (type, pack type, dimensions, weight) a channel's shipments start from.
 *
 * The admin types the weight in kilograms; KilogramsToGramsTransformer converts it to the grams
 * the entity keeps. The upper bounds are plugin-side sanity limits against typing mistakes, not
 * Polkurier limits; the content rules (every dimension and the weight above zero) are the domain
 * rules, applied by the ValidParcelTemplate class constraint.
 *
 * The hidden "version" field (OptimisticLockVersionType) carries the optimistic-lock version the form was opened
 * with (SEC-19): Doctrine compares it on update, so a save based on values another administrator has changed
 * meanwhile is refused instead of overwriting them.
 *
 * @internal
 */
final class ParcelTemplateType extends AbstractType
{
    public const MAX_DIMENSION_CM = 1000;

    public const MAX_WEIGHT_GRAMS = 2_000_000;

    /**
     * @param class-string<ChannelInterface>      $channelClass        resource model class of Sylius channels
     * @param class-string<ParcelTemplateInterface> $parcelTemplateClass resource model class of the parcel template
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly string $parcelTemplateClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $template = $builder->getData();
        $persisted = $template instanceof ParcelTemplateInterface && null !== $template->getId();

        $builder
            ->add('version', OptimisticLockVersionType::class)
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'label' => 'sylius.ui.channel',
                'disabled' => $persisted,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                'choice_label' => static fn (ChannelInterface $channel): string => sprintf('%s (%s)', $channel->getName() ?? '', $channel->getCode() ?? ''),
                'constraints' => [new NotBlank(message: 'polkurier_sylius.parcel_template.channel_required')],
            ])
            ->add('name', TextType::class, [
                'label' => 'polkurier_sylius.form.parcel_template.name',
                'constraints' => [
                    new NotBlank(message: 'polkurier_sylius.parcel_template.name_required'),
                    new Length(max: 64, maxMessage: 'polkurier_sylius.parcel_template.name_too_long'),
                ],
            ])
            ->add('shipmentType', EnumType::class, [
                'class' => ShipmentType::class,
                'label' => 'polkurier_sylius.form.parcel_template.shipmentType',
                'choice_label' => static fn (ShipmentType $type): string => 'polkurier_sylius.shipment_type.' . $type->value,
            ])
            ->add('packType', EnumType::class, [
                'class' => PackType::class,
                'label' => 'polkurier_sylius.form.parcel_template.packType',
                'choice_label' => static fn (PackType $type): string => 'polkurier_sylius.pack_type.' . $type->value,
            ])
            ->add('lengthCm', IntegerType::class, $this->dimensionOptions('lengthCm'))
            ->add('widthCm', IntegerType::class, $this->dimensionOptions('widthCm'))
            ->add('heightCm', IntegerType::class, $this->dimensionOptions('heightCm'))
            ->add('weight', NumberType::class, [
                'label' => 'polkurier_sylius.form.parcel_template.weight',
                'property_path' => 'weightGrams',
                'scale' => 3,
                'required' => false,
                'invalid_message' => 'polkurier_sylius.parcel_template.weight_invalid',
                'constraints' => [new LessThanOrEqual(self::MAX_WEIGHT_GRAMS, message: 'polkurier_sylius.parcel_template.weight_too_large')],
            ])
            ->add('default', CheckboxType::class, [
                'label' => 'polkurier_sylius.form.parcel_template.default',
                'required' => false,
                'help' => 'polkurier_sylius.form.parcel_template.default_help',
            ]);

        $builder->get('weight')->addModelTransformer(new KilogramsToGramsTransformer());
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->parcelTemplateClass,
            'constraints' => [
                new UniqueEntity(fields: ['channel', 'name'], message: 'polkurier_sylius.parcel_template.unique', errorPath: 'name'),
                new ValidParcelTemplate(),
            ],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_parcel_template';
    }

    /**
     * @return array{label: string, required: false, invalid_message: string, constraints: list<LessThanOrEqual>}
     */
    private function dimensionOptions(string $field): array
    {
        return [
            'label' => 'polkurier_sylius.form.parcel_template.' . $field,
            'required' => false,
            'invalid_message' => 'polkurier_sylius.parcel_template.dimension_invalid',
            'constraints' => [new LessThanOrEqual(self::MAX_DIMENSION_CM, message: 'polkurier_sylius.parcel_template.dimension_too_large')],
        ];
    }
}
