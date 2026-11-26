<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\DataTransformer\KilogramsToGramsTransformer;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\Model\ParcelRowData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Range;

/**
 * One parcel row of the shipment draft form (ADR-0014 W5): dimensions, weight, amount and pack type of a ParcelRowData.
 *
 * Used only as the entry type of the "parcels" collection of ShipmentDraftType. The fields carry no range constraint
 * except the amount (1..WireLimits::PARCEL_MAX_AMOUNT): the dimensions, the weight and the pack type are checked by
 * ShipmentDraftFormData::validate(), and only when the parcel list differs from the inherited parcel, so an untouched
 * zero parcel of a channel without a template can still be saved. The weight is typed in kilograms and kept in grams.
 *
 * @internal
 */
final class ShipmentDraftParcelType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('lengthCm', IntegerType::class, self::dimensionOptions('lengthCm'))
            ->add('widthCm', IntegerType::class, self::dimensionOptions('widthCm'))
            ->add('heightCm', IntegerType::class, self::dimensionOptions('heightCm'))
            ->add('weight', NumberType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.weight',
                'property_path' => 'weightGrams',
                'scale' => 3,
                'required' => false,
                'invalid_message' => 'polkurier_sylius.parcel_template.weight_invalid',
            ])
            ->add('amount', IntegerType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.amount',
                'required' => false,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.amount_invalid',
                'constraints' => [new Range(min: 1, max: WireLimits::PARCEL_MAX_AMOUNT, notInRangeMessage: 'polkurier_sylius.shipment_draft_form.amount_range')],
            ])
            ->add('packType', ChoiceType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.packType',
                'required' => false,
                'placeholder' => false,
                'choices' => array_column(PackType::cases(), 'value'),
                'choice_label' => static fn (string $value): string => 'polkurier_sylius.pack_type.' . $value,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ]);

        $builder->get('weight')->addModelTransformer(new KilogramsToGramsTransformer());
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ParcelRowData::class,
            'error_bubbling' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_shipment_draft_parcel';
    }

    /**
     * @return array{label: string, required: false, invalid_message: string}
     */
    private static function dimensionOptions(string $field): array
    {
        return [
            'label' => 'polkurier_sylius.form.shipment_draft.' . $field,
            'required' => false,
            'invalid_message' => 'polkurier_sylius.parcel_template.dimension_invalid',
        ];
    }
}
