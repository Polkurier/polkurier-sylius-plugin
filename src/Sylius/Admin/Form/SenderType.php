<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidSender;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.sender" resource (ADR-0011, decision 4): the sender address
 * a channel's shipments are sent from.
 *
 * Field lengths only keep the data within the table columns; the content rules (required fields,
 * postcode, phone, e-mail, country) are the domain rules, applied by the ValidSender class
 * constraint so the form and the shipment draft cannot disagree. The drop-off point is a provider
 * plus a point id, both or neither; confirming it is a separate admin action (ConfirmSenderPointAction). The channel is chosen when the
 * sender is created and read-only afterwards.
 *
 * The hidden "version" field (OptimisticLockVersionType) carries the optimistic-lock version the form was opened
 * with (SEC-19): Doctrine compares it on update, so a save based on values another administrator has changed
 * meanwhile is refused instead of overwriting them.
 *
 * @internal
 */
final class SenderType extends AbstractType
{
    /**
     * @param class-string<ChannelInterface> $channelClass resource model class of Sylius channels
     * @param class-string<SenderInterface>  $senderClass  resource model class of the sender
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly string $senderClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $sender = $builder->getData();
        $persisted = $sender instanceof SenderInterface && null !== $sender->getId();

        $builder
            ->add('version', OptimisticLockVersionType::class)
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'label' => 'sylius.ui.channel',
                'disabled' => $persisted,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                'choice_label' => static fn (ChannelInterface $channel): string => sprintf('%s (%s)', $channel->getName() ?? '', $channel->getCode() ?? ''),
                'constraints' => [new NotBlank(message: 'polkurier_sylius.sender.channel_required')],
            ])
            ->add('name', TextType::class, [
                'label' => 'polkurier_sylius.form.sender.name',
                'constraints' => [
                    new NotBlank(message: 'polkurier_sylius.sender.name_required'),
                    new Length(max: 64, maxMessage: 'polkurier_sylius.sender.too_long'),
                ],
            ])
            ->add('company', TextType::class, $this->textOptions('company'))
            ->add('person', TextType::class, $this->textOptions('person'))
            ->add('street', TextType::class, $this->textOptions('street'))
            ->add('houseNumber', TextType::class, $this->textOptions('houseNumber'))
            ->add('flatNumber', TextType::class, $this->textOptions('flatNumber'))
            ->add('postcode', TextType::class, $this->textOptions('postcode'))
            ->add('city', TextType::class, $this->textOptions('city'))
            ->add('countryCode', CountryType::class, [
                'label' => 'polkurier_sylius.form.sender.countryCode',
                'alpha3' => false,
            ])
            ->add('email', EmailType::class, $this->textOptions('email'))
            ->add('phone', TextType::class, $this->textOptions('phone', 32))
            ->add('pointProvider', ChoiceType::class, [
                'label' => 'polkurier_sylius.form.sender.pointProvider',
                'required' => false,
                'placeholder' => 'polkurier_sylius.form.sender.pointProvider_none',
                'choices' => array_values(array_unique(PointServiceRegistry::SENDER_SERVICES)),
                'choice_label' => static fn (string $provider): string => 'polkurier_sylius.ui.point_provider.' . $provider,
                'help' => 'polkurier_sylius.form.sender.pointProvider_help',
            ])
            ->add('pointId', TextType::class, $this->textOptions('pointId'))
            ->add('default', CheckboxType::class, [
                'label' => 'polkurier_sylius.form.sender.default',
                'required' => false,
                'help' => 'polkurier_sylius.form.sender.default_help',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->senderClass,
            'constraints' => [
                new UniqueEntity(fields: ['channel', 'name'], message: 'polkurier_sylius.sender.unique', errorPath: 'name'),
                new ValidSender(),
            ],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_sender';
    }

    /**
     * Length is left to ValidSender, whose wire limits are tighter than the columns, so the admin sees
     * one message per field; only a field the domain does not bound by length gets a column guard.
     *
     * @param int<1, max>|null $columnLength column length, for fields the domain rules do not bound
     *
     * @return array{label: string, required: false, constraints: list<Length>}
     */
    private function textOptions(string $field, ?int $columnLength = null): array
    {
        return [
            'label' => 'polkurier_sylius.form.sender.' . $field,
            'required' => false,
            'constraints' => null === $columnLength ? [] : [new Length(max: $columnLength, maxMessage: 'polkurier_sylius.sender.too_long')],
        ];
    }
}
