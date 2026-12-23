<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;
use Polkurier\SyliusPlugin\Application\Draft\DraftServiceChoice;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldDefinition;
use Polkurier\SyliusPlugin\Domain\Carrier\AdditionalFieldType;
use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Domain\Shipment\CodReturn;
use Polkurier\SyliusPlugin\Domain\Shipment\CodSettlement;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentType;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\Model\ShipmentDraftFormData;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceNameLabels;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\ChoiceList\Loader\CallbackChoiceLoader;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;

/**
 * Admin form that edits the stored draft of one Polkurier shipment (ADR-0011, P6): sender, shipment
 * type, parcel, description, the recipient (ADR-0014 W3) and (P7) cash on delivery and insurance.
 *
 * Works on ShipmentDraftFormData and is rendered by the draft page (ShipmentDraftPageRenderer),
 * submitted to UpdateShipmentDraftAction. The sender choices are limited to the senders of the order's
 * channel (option "channel_code"), so a sender of another channel cannot be submitted. The shipment type, the
 * parcel, the description, the insurance and the additional services have no switch: they show the values the
 * draft sends and count as changed only when they differ from the inherited ones (ADR-0014 D10, W2b-2). The
 * recipient fields (person, company, street split, postcode, city, phone, e-mail; W3) and the cash on delivery work
 * the same way (W2b-3); the recipient fields carry no constraint here, because ShipmentDraftFormData::validate() checks
 * only the ones that differ from the order (RecipientEditRules, W3-D5). An empty recipient field inherits the order
 * value, except the company: a cleared company is "explicitly no company" (W3-D4). The recipient fields have the
 * browser's autocomplete off. The country and the pickup point are not fields. The parcels (ADR-0014 W5) are the collection
 * "parcels" of ShipmentDraftParcelType rows (weight typed in kilograms, kept in grams); a PRE_SUBMIT listener keeps at most
 * WireLimits::PARCEL_MAX_ROWS + 1 submitted rows, so an oversized submission builds a bounded number of row forms and is
 * still reported as too long by ShipmentDraftFormData::validate(). The
 * COD payout accounts are limited to the channel's bank accounts (labelled with the masked number,
 * never the full one); the COD settlement term and return method (W4) are required enum selects without a
 * placeholder, always submitted, and the bank account is only used for the bank transfer return; COD amount and insurance are typed in PLN and kept in grosze. The CSRF token is bound to the shipment ("shipment_id").
 *
 * The label address (P11a) is one choice: inherit the channel default (its name shown in the label),
 * explicitly none, or one of the order channel's templates. The templates and the channel default are
 * read in one query, only when the form is rendered or submitted; a template of another channel is not
 * a choice, so it cannot be submitted.
 *
 * The additional services (P13 S2) are a multiple checkbox choice limited to
 * the option "offered_services" (ShipmentDraft::offeredServices()), so a service the draft does not offer
 * cannot be submitted.
 *
 * The service (ADR-0014 W6) is a select limited to the option "service_choices" (OfferedDraftServices::forDraft(), keyed by
 * code): that list is the only whitelist, so a code outside it makes the form invalid and nothing is saved. The options are
 * grouped into courier and pickup point services; a service the active account does not offer (kept because the draft uses
 * it, W6-D3) is labelled so, and the mapping's service is marked as the default. The option "service_placeholder" adds an
 * empty choice for a draft without any service (no mapping and no choice). Names come from the untrusted carrier list and
 * are passed as translation parameters, so they are escaped and never translated. An option shows only the service name;
 * the code is added in parentheses when the same name stands for more than one code in the select (ServiceNameLabels).
 *
 * The carrier fields (P13 S3) are one compound child "additionalFields" with a child per definition in the option
 * "additional_fields" (the service's fields from the carrier list): a choice limited to the listed options, or a text
 * of at most WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES bytes. They are optional in the form, so a draft can be saved
 * partially; the draft reports a missing required field. A name that is not a definition is refused. Labels come from
 * the untrusted API and are shown without translation (escaped by Twig).
 *
 * @internal
 */
final class ShipmentDraftType extends AbstractType
{
    /** Id prefix of the CSRF token of the form, followed by the shipment id. */
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_DRAFT_FORM_PREFIX;

    /**
     * @param class-string<SenderInterface>      $senderClass      resource model class of the sender
     * @param class-string<BankAccountInterface> $bankAccountClass resource model class of the COD bank account
     * @param class-string<CoverAddressInterface> $coverAddressClass resource model class of the label address template (P11a)
     * @param class-string<ChannelShippingDefaultsInterface> $shippingDefaultsClass resource model class of the channel shipping
     *                                                                              defaults, which point at the default template
     */
    public function __construct(
        private readonly string $senderClass,
        private readonly ManagerRegistry $doctrine,
        private readonly string $bankAccountClass,
        private readonly string $coverAddressClass,
        private readonly string $shippingDefaultsClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var string $channelCode checked by configureOptions() */
        $channelCode = $options['channel_code'];

        /** @var array<string, DraftServiceChoice> $serviceChoices checked by configureOptions() */
        $serviceChoices = $options['service_choices'];

        $serviceLabels = ServiceNameLabels::forList(array_map(
            static fn (string $code, DraftServiceChoice $choice): array => [$code, $choice->name],
            array_map('strval', array_keys($serviceChoices)),
            $serviceChoices,
        ));

        $builder
            ->add('serviceCode', ChoiceType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.serviceCode',
                'required' => false,
                'placeholder' => true === $options['service_placeholder'] ? 'polkurier_sylius.form.shipment_draft.serviceCode_choose' : false,
                'choices' => array_map('strval', array_keys($serviceChoices)),
                'choice_label' => static fn (string $code): string => match (true) {
                    true !== ($serviceChoices[$code] ?? null)?->available => 'polkurier_sylius.form.shipment_draft.serviceCode_unavailable',
                    $serviceChoices[$code]->default => 'polkurier_sylius.form.shipment_draft.serviceCode_default',
                    default => 'polkurier_sylius.form.shipment_draft.serviceCode_option',
                },
                'choice_translation_parameters' => static fn (string $code): array => [
                    '%name%' => $serviceLabels->label($code, ($serviceChoices[$code] ?? null)?->name),
                ],
                'group_by' => static fn (string $code): string => true === ($serviceChoices[$code] ?? null)?->pointService
                    ? 'polkurier_sylius.form.shipment_draft.serviceCode_group.point'
                    : 'polkurier_sylius.form.shipment_draft.serviceCode_group.courier',
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('senderId', EntityType::class, [
                'class' => $this->senderClass,
                'label' => 'polkurier_sylius.form.shipment_draft.sender',
                'required' => false,
                'placeholder' => 'polkurier_sylius.form.shipment_draft.sender_default',
                'choice_value' => 'id',
                'choice_label' => 'name',
                'query_builder' => static fn (EntityRepository $repository) => $repository->createQueryBuilder('sender')
                    ->innerJoin('sender.channel', 'channel')
                    ->andWhere('channel.code = :channelCode')
                    ->setParameter('channelCode', $channelCode)
                    ->orderBy('sender.name', 'ASC'),
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('shipmentType', ChoiceType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.shipmentType',
                'required' => false,
                'placeholder' => false,
                'choices' => array_column(ShipmentType::cases(), 'value'),
                'choice_label' => static fn (string $value): string => 'polkurier_sylius.shipment_type.' . $value,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('parcels', CollectionType::class, self::parcelsOptions())
            ->add('description', TextType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.description',
                'required' => false,
                'constraints' => [new Length(max: WireLimits::DESCRIPTION_MAX_BYTES, maxMessage: 'polkurier_sylius.shipment_draft_form.too_long')],
            ])
            ->add('person', TextType::class, self::recipientOptions('person'))
            ->add('company', TextType::class, self::recipientOptions('company', [
                // A cleared company is "explicitly no company" (ADR-0014 W3-D4), not "inherit".
                'empty_data' => '',
                'help' => 'polkurier_sylius.form.shipment_draft.company_help',
            ]))
            ->add('street', TextType::class, self::recipientOptions('street', ['help' => 'polkurier_sylius.form.shipment_draft.street_help']))
            ->add('houseNumber', TextType::class, self::recipientOptions('houseNumber'))
            ->add('flatNumber', TextType::class, self::recipientOptions('flatNumber'))
            ->add('postcode', TextType::class, self::recipientOptions('postcode'))
            ->add('city', TextType::class, self::recipientOptions('city'))
            ->add('phone', TelType::class, self::recipientOptions('phone', ['help' => 'polkurier_sylius.form.shipment_draft.phone_help']))
            ->add('email', EmailType::class, self::recipientOptions('email'))
            ->add('streetSplitConfirmed', CheckboxType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.streetSplitConfirmed',
                'help' => 'polkurier_sylius.form.shipment_draft.streetSplitConfirmed_help',
                'required' => false,
            ])
            ->add('codEnabled', CheckboxType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.codEnabled',
                'help' => 'polkurier_sylius.form.shipment_draft.codEnabled_help',
                'required' => false,
            ])
            ->add('codAmount', MoneyType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.codAmount',
                'help' => 'polkurier_sylius.form.shipment_draft.codAmount_help',
                'property_path' => 'codAmountMinor',
                'currency' => 'PLN',
                'divisor' => 100,
                'input' => 'integer',
                'required' => false,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.money_invalid',
            ])
            ->add('codBankAccountId', EntityType::class, [
                'class' => $this->bankAccountClass,
                'label' => 'polkurier_sylius.form.shipment_draft.codBankAccount',
                'required' => false,
                'placeholder' => 'polkurier_sylius.form.shipment_draft.cod_bank_account_default',
                'choice_value' => 'id',
                'choice_label' => static fn (BankAccountInterface $account): string => $account->getName() . ' (' . BankAccountMask::mask((string) $account->getNumber()) . ')',
                'choice_translation_domain' => false,
                'query_builder' => static fn (EntityRepository $repository) => $repository->createQueryBuilder('account')
                    ->innerJoin('account.channel', 'channel')
                    ->andWhere('channel.code = :channelCode')
                    ->setParameter('channelCode', $channelCode)
                    ->orderBy('account.name', 'ASC'),
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('codSettlement', EnumType::class, [
                'class' => CodSettlement::class,
                'label' => 'polkurier_sylius.form.shipment_draft.codSettlement',
                'help' => 'polkurier_sylius.form.shipment_draft.codSettlement_help',
                'required' => true,
                'expanded' => false,
                'choice_label' => static fn (CodSettlement $settlement): string => 'polkurier_sylius.cod_settlement.' . $settlement->value,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('codReturn', EnumType::class, [
                'class' => CodReturn::class,
                'label' => 'polkurier_sylius.form.shipment_draft.codReturn',
                'help' => 'polkurier_sylius.form.shipment_draft.codReturn_help',
                'required' => true,
                'expanded' => false,
                'choice_label' => static fn (CodReturn $return): string => 'polkurier_sylius.cod_return.' . $return->value,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('insurance', MoneyType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.insurance',
                'help' => 'polkurier_sylius.form.shipment_draft.insurance_help',
                'property_path' => 'insuranceMinor',
                'currency' => 'PLN',
                'divisor' => 100,
                'input' => 'integer',
                'required' => false,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.money_invalid',
            ])
            ->add('coverAddress', ChoiceType::class, $this->coverAddressOptions($channelCode))
            ->add('additionalServices', ChoiceType::class, [
                'label' => 'polkurier_sylius.form.shipment_draft.additional_services',
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'choices' => $options['offered_services'],
                'choice_value' => static fn (?AdditionalService $service): ?string => $service?->value,
                'choice_label' => static fn (AdditionalService $service): string => 'polkurier_sylius.ui.additional_service.' . $service->value,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ])
            ->add('version', HiddenType::class, ['required' => false])
            ->add('basis', HiddenType::class, ['required' => false]);

        /** @var list<AdditionalFieldDefinition> $definitions checked by configureOptions() */
        $definitions = $options['additional_fields'];
        $this->addAdditionalFields($builder, $definitions);

        // Bounds the number of row forms built from an untrusted submission (W5-D3); ShipmentDraftFormData::validate()
        // still reports a list over the limit, so nothing is truncated silently.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, [self::class, 'boundSubmittedParcels']);
        $builder->get('version')->addModelTransformer(new CallbackTransformer(
            static fn (?int $version): string => null === $version ? '' : (string) $version,
            static fn (?string $version): ?int => null === $version || '' === $version || !ctype_digit($version) ? null : (int) $version,
        ));
        // The sender is edited as an id; EntityType works on the entity.
        $builder->get('senderId')->addModelTransformer(new CallbackTransformer(
            fn (?int $id): ?object => null === $id ? null : $this->doctrine->getRepository($this->senderClass)->find($id),
            static fn (?SenderInterface $sender): ?int => $sender?->getId(),
        ));
        $builder->get('codBankAccountId')->addModelTransformer(new CallbackTransformer(
            fn (?int $id): ?object => null === $id ? null : $this->doctrine->getRepository($this->bankAccountClass)->find($id),
            static fn (?BankAccountInterface $account): ?int => $account?->getId(),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setRequired(['channel_code', 'shipment_id', 'offered_services', 'additional_fields'])
            ->setAllowedTypes('channel_code', 'string')
            ->setAllowedTypes('offered_services', 'array')
            ->setAllowedTypes('additional_fields', 'array')
            ->setAllowedTypes('shipment_id', 'int')
            ->setDefaults([
                'service_choices' => [],
                'service_placeholder' => false,
                'data_class' => ShipmentDraftFormData::class,
                'csrf_token_id' => static fn (Options $options): string => self::CSRF_TOKEN_PREFIX . $options['shipment_id'],
                'constraints' => [new Callback([ShipmentDraftFormData::class, 'validate'])],
            ])
            ->setAllowedTypes('service_choices', 'array')
            ->setAllowedTypes('service_placeholder', 'bool');
    }

    /**
     * Adds the carrier-field group (P13 S3) with a child per definition; nothing is added without definitions.
     *
     * @param list<AdditionalFieldDefinition> $definitions
     */
    private function addAdditionalFields(FormBuilderInterface $builder, array $definitions): void
    {
        if ([] === $definitions) {
            return;
        }

        $group = $builder->create('additionalFields', FormType::class, [
            'label' => 'polkurier_sylius.form.shipment_draft.additional_fields',
            'required' => false,
            'allow_extra_fields' => false,
            'extra_fields_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            'error_bubbling' => false,
        ]);
        foreach ($definitions as $definition) {
            $common = [
                'label' => $definition->label,
                'translation_domain' => false,
                'required' => false,
                'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
            ];
            if (AdditionalFieldType::Select === $definition->type) {
                $labels = $definition->getOptions();
                $group->add($definition->name, ChoiceType::class, $common + [
                    'choices' => array_map('strval', array_keys($labels)),
                    'choice_label' => static fn (string $value): string => $labels[$value] ?? $value,
                    'choice_translation_domain' => false,
                    'placeholder' => '',
                ]);

                continue;
            }
            $group->add($definition->name, TextType::class, $common + [
                'constraints' => [new Length(max: WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES, countUnit: Length::COUNT_BYTES, maxMessage: 'polkurier_sylius.shipment_draft_form.too_long')],
                'attr' => ['maxlength' => WireLimits::ADDITIONAL_FIELD_VALUE_MAX_BYTES],
            ]);
        }
        $builder->add($group);
    }

    /**
     * Options of the "parcels" collection (ADR-0014 W5). Shared with ShipmentDraftParcelsComponent, which renders the
     * same collection in a form of the same name, so its fields get the names and ids of the full draft form (W7e).
     *
     * @return array<string, mixed>
     */
    public static function parcelsOptions(): array
    {
        return [
            'label' => false,
            'entry_type' => ShipmentDraftParcelType::class,
            'entry_options' => ['label' => false],
            'allow_add' => true,
            'allow_delete' => true,
            // Rows are added and removed by the server (UpdateShipmentDraftAction, ShipmentDraftParcelsComponent), never by a
            // client-side prototype.
            'prototype' => false,
            'by_reference' => false,
            'error_bubbling' => false,
            'required' => false,
        ];
    }

    /**
     * PRE_SUBMIT listener of the root form: keeps at most WireLimits::PARCEL_MAX_ROWS + 1 submitted parcel rows and
     * re-indexes them to a list, before the collection builds a row form per entry. One row over the limit is kept so
     * that ShipmentDraftFormData::validate() reports the list as too long (W5-D3) instead of saving a cut list; a
     * submission of thousands of rows therefore costs at most eleven row forms. A non-array value is left to the
     * collection, which refuses it.
     *
     * @param FormEvent $event event carrying the raw submitted array of the form
     */
    public static function boundSubmittedParcels(FormEvent $event): void
    {
        $submitted = $event->getData();
        if (!is_array($submitted) || !is_array($submitted['parcels'] ?? null)) {
            return;
        }
        $submitted['parcels'] = array_slice(array_values($submitted['parcels']), 0, WireLimits::PARCEL_MAX_ROWS + 1);
        $event->setData($submitted);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_shipment_draft';
    }

    /**
     * Options of the label address choice (P11a): "inherit", "none", then the template ids of the channel.
     *
     * @return array<string, mixed>
     */
    private function coverAddressOptions(string $channelCode): array
    {
        // Read once per form, and only when the choices are needed (render or submit).
        $templates = null;
        $load = function () use ($channelCode, &$templates): array {
            return $templates ??= $this->coverAddressTemplates($channelCode);
        };

        return [
            'label' => 'polkurier_sylius.form.shipment_draft.coverAddress',
            'help' => 'polkurier_sylius.form.shipment_draft.coverAddress_help',
            'required' => false,
            'placeholder' => false,
            'choice_loader' => new CallbackChoiceLoader(static fn (): array => [
                ShipmentDraftFormData::COVER_ADDRESS_INHERIT,
                ShipmentDraftFormData::COVER_ADDRESS_NONE,
                ...array_map('strval', array_keys($load()['names'])),
            ]),
            'choice_label' => static function (string $choice) use ($load): string {
                $loaded = $load();

                return match ($choice) {
                    ShipmentDraftFormData::COVER_ADDRESS_INHERIT => null !== $loaded['defaultId'] && isset($loaded['names'][$loaded['defaultId']])
                        ? 'polkurier_sylius.form.shipment_draft.coverAddress_inherit'
                        : 'polkurier_sylius.form.shipment_draft.coverAddress_inherit_none',
                    ShipmentDraftFormData::COVER_ADDRESS_NONE => 'polkurier_sylius.form.shipment_draft.coverAddress_none',
                    default => $loaded['names'][(int) $choice] ?? $choice,
                };
            },
            'choice_translation_parameters' => static function (string $choice) use ($load): array {
                $loaded = $load();
                if (ShipmentDraftFormData::COVER_ADDRESS_INHERIT !== $choice || null === $loaded['defaultId']) {
                    return [];
                }

                return ['%name%' => $loaded['names'][$loaded['defaultId']] ?? ''];
            },
            'invalid_message' => 'polkurier_sylius.shipment_draft_form.invalid',
        ];
    }

    /**
     * The label address templates of the channel by id, and the one the channel defaults point at; one query.
     *
     * @return array{names: array<int, string>, defaultId: int|null}
     */
    private function coverAddressTemplates(string $channelCode): array
    {
        $repository = $this->doctrine->getRepository($this->coverAddressClass);
        if (!$repository instanceof EntityRepository) {
            return ['names' => [], 'defaultId' => null];
        }

        /** @var list<array{id: int|string, name: string|null, defaultsId: int|string|null}> $rows */
        $rows = $repository->createQueryBuilder('address')
            ->select('address.id AS id', 'address.name AS name', 'defaults.id AS defaultsId')
            ->innerJoin('address.channel', 'channel')
            ->leftJoin($this->shippingDefaultsClass, 'defaults', Join::WITH, 'defaults.coverAddress = address AND defaults.channel = channel')
            ->andWhere('channel.code = :channelCode')
            ->setParameter('channelCode', $channelCode)
            ->orderBy('address.name', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $names = [];
        $defaultId = null;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $names[$id] = (string) $row['name'];
            if (null !== $row['defaultsId']) {
                $defaultId = $id;
            }
        }

        return ['names' => $names, 'defaultId' => $defaultId];
    }

    /**
     * Options of a recipient field (ADR-0014 W3-D11): optional, without length constraints (ShipmentDraftFormData::validate()
     * judges only the changed fields), and with the browser's autofill off, so the admin's own address book never
     * replaces the order data silently.
     *
     * @param array<string, mixed> $extra options added to or replacing the defaults
     *
     * @return array<string, mixed>
     */
    private static function recipientOptions(string $field, array $extra = []): array
    {
        return $extra + [
            'label' => 'polkurier_sylius.form.shipment_draft.' . $field,
            'required' => false,
            'attr' => ['autocomplete' => 'off'],
        ];
    }
}
