<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Doctrine\ORM\EntityRepository;
use Polkurier\SyliusPlugin\Application\Tracking\CustomerOrderTracking;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\AutoShipRule;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Polkurier\SyliusPlugin\Domain\Shipment\WeightUnit;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidShippingDefaults;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.shipping_defaults" resource (slice P9): the weight unit, the
 * contents description template, the default insurance and the default cash on delivery settlement term and
 * return method (W4c) of a channel's shipment drafts.
 *
 * The content rules live in the ValidShippingDefaults class constraint so the form and the shipment
 * draft cannot disagree. The channel is chosen when the defaults are created and read-only afterwards;
 * one row per channel is enforced by UniqueEntity. A non-fixed insurance mode drops the typed amount
 * after the submit (before validation), so a stale amount is never stored.
 *
 * The optional label address (P11a) is chosen from the templates of the defaults' own channel; empty means
 * none, because every use orders a paid service. When the channel is still being chosen (create form) the
 * list shows all templates and the submit narrows it to the submitted channel, so a template of another
 * channel is rejected as an invalid choice.
 *
 * The default additional services (P13 S2) are a multiple checkbox choice limited to the services a channel may
 * enable by default (AdditionalService::isChannelDefaultCandidate()); the entity stores their codes. Empty means
 * none, because every service is paid.
 *
 * The carrier logos switch (ADR-0020) is the only field that does not feed the drafts: it turns the carrier logo
 * next to Polkurier-mapped shipping methods on the channel's shop shipping step on or off (off by default).
 *
 * The customer status e-mails (ADR-0027) are a multiple checkbox choice of the statuses a customer may be e-mailed
 * about (PolkurierOrderStatus::customerEmailStatuses()); the entity stores their codes, normalises the order and moves
 * the "since" date only when the list changes. Empty means no e-mail; a forged code is an invalid choice.
 *
 * The order state rule (ADR-0034) is a choice of the moment the plugin marks the Sylius shipment as shipped; the empty
 * choice means never and is the default. The entity moves its "since" date only when the rule changes. The e-mail
 * switch decides whether that automatic ship sends the Sylius shipment confirmation e-mail (on by default).
 *
 * The hidden "version" field (OptimisticLockVersionType) carries the optimistic-lock version the form was opened
 * with (SEC-19): Doctrine compares it on update, so a save based on values another administrator has changed
 * meanwhile is refused instead of overwriting them.
 *
 * @internal
 */
final class ShippingDefaultsType extends AbstractType
{
    /**
     * @param class-string<ChannelInterface>                 $channelClass          resource model class of Sylius channels
     * @param class-string<ChannelShippingDefaultsInterface> $shippingDefaultsClass resource model class of the defaults
     * @param class-string<CoverAddressInterface>            $coverAddressClass     resource model class of the label address template
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly string $shippingDefaultsClass,
        private readonly string $coverAddressClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $defaults = $builder->getData();
        $persisted = $defaults instanceof ChannelShippingDefaultsInterface && null !== $defaults->getId();

        $builder
            ->add('version', OptimisticLockVersionType::class)
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'label' => 'sylius.ui.channel',
                'disabled' => $persisted,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                'choice_label' => static fn (ChannelInterface $channel): string => sprintf('%s (%s)', $channel->getName() ?? '', $channel->getCode() ?? ''),
                'constraints' => [new NotBlank(message: 'polkurier_sylius.shipping_defaults.channel_required')],
            ])
            ->add('weightUnit', EnumType::class, [
                'class' => WeightUnit::class,
                'label' => 'polkurier_sylius.form.shipping_defaults.weight_unit',
                'help' => 'polkurier_sylius.form.shipping_defaults.weight_unit_help',
                'choice_label' => static fn (WeightUnit $unit): string => 'polkurier_sylius.shipping_defaults.weight_unit.' . $unit->value,
                'placeholder' => false,
                'empty_data' => WeightUnit::Kilogram->value,
            ])
            ->add('codSettlement', EnumType::class, [
                'class' => CodSettlement::class,
                'label' => 'polkurier_sylius.form.shipping_defaults.cod_settlement',
                'help' => 'polkurier_sylius.form.shipping_defaults.cod_settlement_help',
                'choice_label' => static fn (CodSettlement $settlement): string => 'polkurier_sylius.cod_settlement.' . $settlement->value,
                'placeholder' => false,
                'empty_data' => CodSettlement::DEFAULT->value,
            ])
            ->add('codReturn', EnumType::class, [
                'class' => CodReturn::class,
                'label' => 'polkurier_sylius.form.shipping_defaults.cod_return',
                'help' => 'polkurier_sylius.form.shipping_defaults.cod_return_help',
                'choice_label' => static fn (CodReturn $return): string => 'polkurier_sylius.cod_return.' . $return->value,
                'placeholder' => false,
                'empty_data' => CodReturn::DEFAULT->value,
            ])
            ->add('descriptionTemplate', TextType::class, [
                'label' => 'polkurier_sylius.form.shipping_defaults.description_template',
                'help' => 'polkurier_sylius.form.shipping_defaults.description_template_help',
                'help_translation_parameters' => ['%placeholder%' => DescriptionTemplate::PLACEHOLDER, '%max%' => (string) WireLimits::DESCRIPTION_MAX_BYTES],
                'attr' => ['maxlength' => DescriptionTemplate::MAX_TEMPLATE_LENGTH, 'autocomplete' => 'off'],
                'constraints' => [new Length(max: DescriptionTemplate::MAX_TEMPLATE_LENGTH, maxMessage: 'polkurier_sylius.shipping_defaults.description_too_long')],
            ])
            ->add('insuranceMode', EnumType::class, [
                'class' => InsuranceDefaultMode::class,
                'label' => 'polkurier_sylius.form.shipping_defaults.insurance_mode',
                'help' => 'polkurier_sylius.form.shipping_defaults.insurance_mode_help',
                'choice_label' => static fn (InsuranceDefaultMode $mode): string => 'polkurier_sylius.shipping_defaults.insurance_mode.' . $mode->value,
                'placeholder' => false,
                'empty_data' => InsuranceDefaultMode::None->value,
            ])
            ->add('insuranceAmount', MoneyType::class, [
                'label' => 'polkurier_sylius.form.shipping_defaults.insurance_amount',
                'help' => 'polkurier_sylius.form.shipping_defaults.insurance_amount_help',
                'property_path' => 'insuranceAmountMinor',
                'currency' => 'PLN',
                'divisor' => 100,
                'input' => 'integer',
                'required' => false,
                'invalid_message' => 'polkurier_sylius.shipping_defaults.money_invalid',
            ]);
        $builder->add('defaultServices', ChoiceType::class, [
            'label' => 'polkurier_sylius.form.shipping_defaults.default_services',
            'help' => 'polkurier_sylius.form.shipping_defaults.default_services_help',
            'required' => false,
            'multiple' => true,
            'expanded' => true,
            // The entity stores the codes, so the choices are the code strings.
            'choices' => array_values(array_map(
                static fn (AdditionalService $service): string => $service->value,
                array_filter(AdditionalService::cases(), static fn (AdditionalService $service): bool => $service->isChannelDefaultCandidate()),
            )),
            'choice_label' => static fn (string $code): string => 'polkurier_sylius.ui.additional_service.' . $code,
            'invalid_message' => 'polkurier_sylius.shipping_defaults.default_services_invalid',
        ]);
        $builder->add('carrierLogosEnabled', CheckboxType::class, [
            'label' => 'polkurier_sylius.form.shipping_defaults.carrier_logos',
            'help' => 'polkurier_sylius.form.shipping_defaults.carrier_logos_help',
            'required' => false,
        ]);
        $builder->add('customerTrackingEnabled', CheckboxType::class, [
            'label' => 'polkurier_sylius.form.shipping_defaults.customer_tracking',
            'help' => 'polkurier_sylius.form.shipping_defaults.customer_tracking_help',
            'required' => false,
        ]);
        $builder->add('customerStatusEmails', ChoiceType::class, [
            'label' => 'polkurier_sylius.form.shipping_defaults.customer_status_emails',
            'help' => 'polkurier_sylius.form.shipping_defaults.customer_status_emails_help',
            'required' => false,
            'invalid_message' => 'polkurier_sylius.shipping_defaults.customer_status_emails_invalid',
            'multiple' => true,
            'expanded' => true,
            // The entity stores the status codes, so the choices are the code strings; the label comes from the status key.
            'choices' => array_map(static fn (PolkurierOrderStatus $status): string => $status->value, PolkurierOrderStatus::customerEmailStatuses()),
            'choice_label' => static fn (string $code): string => 'polkurier_sylius.form.shipping_defaults.customer_status_email.' . CustomerOrderTracking::statusKey(PolkurierOrderStatus::from($code)),
        ]);
        $builder->add('autoShipRule', EnumType::class, [
            'class' => AutoShipRule::class,
            'label' => 'polkurier_sylius.form.shipping_defaults.auto_ship_rule',
            'help' => 'polkurier_sylius.form.shipping_defaults.auto_ship_rule_help',
            'required' => false,
            'placeholder' => 'polkurier_sylius.form.shipping_defaults.auto_ship_rule_choice.never',
            'choice_label' => static fn (AutoShipRule $rule): string => 'polkurier_sylius.form.shipping_defaults.auto_ship_rule_choice.' . $rule->value,
        ]);
        $builder->add('autoShipEmail', CheckboxType::class, [
            'label' => 'polkurier_sylius.form.shipping_defaults.auto_ship_email',
            'help' => 'polkurier_sylius.form.shipping_defaults.auto_ship_email_help',
            'required' => false,
        ]);
        $this->addCoverAddress($builder, $defaults instanceof ChannelShippingDefaultsInterface ? $defaults->getChannel()?->getId() : null);

        // The channel of a new row is known only from the submitted data: narrow the template choice to it.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
            $data = $event->getData();
            $current = $event->getForm()->getData();
            if ($current instanceof ChannelShippingDefaultsInterface && null !== $current->getId()) {
                return;
            }
            $channelId = \is_array($data) && isset($data['channel']) && \is_scalar($data['channel']) && '' !== (string) $data['channel'] ? (int) $data['channel'] : 0;
            $this->addCoverAddress($event->getForm(), $channelId);
        });

        // Runs before the validation listener (priority 0): only a fixed mode keeps its amount.
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if ($data instanceof ChannelShippingDefaultsInterface && InsuranceDefaultMode::Fixed !== $data->getInsuranceMode()) {
                $data->setInsuranceAmountMinor(null);
            }
        }, 10);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->shippingDefaultsClass,
            'constraints' => [
                new UniqueEntity(fields: ['channel'], message: 'polkurier_sylius.shipping_defaults.unique', errorPath: 'channel'),
                new ValidShippingDefaults(),
            ],
        ]);
    }

    /**
     * Adds (or re-adds) the label address select listing the templates of one channel; all templates,
     * labelled with their channel, while the channel is not known yet. An id of 0 lists nothing.
     *
     * @param FormBuilderInterface<mixed>|FormInterface<mixed> $target
     */
    private function addCoverAddress(FormBuilderInterface|FormInterface $target, int|string|null $channelId): void
    {
        $target->add('coverAddress', EntityType::class, [
            'class' => $this->coverAddressClass,
            'label' => 'polkurier_sylius.form.shipping_defaults.cover_address',
            'help' => 'polkurier_sylius.form.shipping_defaults.cover_address_help',
            'required' => false,
            'placeholder' => 'polkurier_sylius.form.shipping_defaults.cover_address_none',
            'query_builder' => static function (EntityRepository $repository) use ($channelId) {
                $query = $repository->createQueryBuilder('cover')
                    ->innerJoin('cover.channel', 'channel')
                    ->addSelect('channel')
                    ->orderBy('channel.code')
                    ->addOrderBy('cover.name');

                return null === $channelId
                    ? $query
                    : $query->andWhere('channel.id = :channelId')->setParameter('channelId', $channelId);
            },
            'choice_label' => static fn (CoverAddressInterface $address): string => null === $address->getChannel()
                ? (string) $address->getName()
                : sprintf('%s (%s)', $address->getName() ?? '', $address->getChannel()->getCode() ?? ''),
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_shipping_defaults';
    }
}
