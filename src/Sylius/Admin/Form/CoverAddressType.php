<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidCoverAddress;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.cover_address" resource (P11a): an address printed on the label
 * instead of the sender's real one, one of several templates of a channel.
 *
 * Field lengths only keep the data within the table columns; the content rules (required fields, postcode,
 * phone, e-mail, `cover_address` limits) are applied by the ValidCoverAddress class constraint so the form
 * and the shipment draft cannot disagree. There is no country (always Poland), no default flag (a template
 * is used only when chosen in the channel shipping defaults or in a draft) and the channel is read-only
 * once the template is saved.
 *
 * The hidden "version" field (OptimisticLockVersionType) carries the optimistic-lock version the form was opened
 * with (SEC-19): Doctrine compares it on update, so a save based on values another administrator has changed
 * meanwhile is refused instead of overwriting them.
 *
 * @internal
 */
final class CoverAddressType extends AbstractType
{
    /**
     * @param class-string<ChannelInterface>      $channelClass      resource model class of Sylius channels
     * @param class-string<CoverAddressInterface> $coverAddressClass resource model class of the template
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly string $coverAddressClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $address = $builder->getData();
        $persisted = $address instanceof CoverAddressInterface && null !== $address->getId();

        $builder
            ->add('version', OptimisticLockVersionType::class)
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'label' => 'sylius.ui.channel',
                'disabled' => $persisted,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                'choice_label' => static fn (ChannelInterface $channel): string => sprintf('%s (%s)', $channel->getName() ?? '', $channel->getCode() ?? ''),
                'constraints' => [new NotBlank(message: 'polkurier_sylius.cover_address.channel_required')],
            ])
            ->add('name', TextType::class, [
                'label' => 'polkurier_sylius.form.cover_address.name',
                'constraints' => [
                    new NotBlank(message: 'polkurier_sylius.cover_address.name_required'),
                    new Length(max: 64, maxMessage: 'polkurier_sylius.cover_address.too_long'),
                ],
            ])
            ->add('company', TextType::class, $this->textOptions('company'))
            ->add('person', TextType::class, $this->textOptions('person'))
            ->add('street', TextType::class, $this->textOptions('street'))
            ->add('houseNumber', TextType::class, $this->textOptions('houseNumber'))
            ->add('flatNumber', TextType::class, $this->textOptions('flatNumber'))
            ->add('postcode', TextType::class, $this->textOptions('postcode'))
            ->add('city', TextType::class, $this->textOptions('city'))
            ->add('email', EmailType::class, $this->textOptions('email'))
            ->add('phone', TextType::class, $this->textOptions('phone'));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->coverAddressClass,
            'constraints' => [
                new UniqueEntity(fields: ['channel', 'name'], message: 'polkurier_sylius.cover_address.unique', errorPath: 'name'),
                new ValidCoverAddress(),
            ],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_cover_address';
    }

    /**
     * Length is left to ValidCoverAddress, whose wire limits are tighter than the columns, so the admin
     * sees one message per field; the phone has no wire length, so it keeps a column guard.
     *
     * @return array{label: string, required: false, constraints: list<Length>}
     */
    private function textOptions(string $field): array
    {
        return [
            'label' => 'polkurier_sylius.form.cover_address.' . $field,
            'required' => false,
            'constraints' => 'phone' === $field ? [new Length(max: 32, maxMessage: 'polkurier_sylius.cover_address.too_long')] : [],
        ];
    }
}
