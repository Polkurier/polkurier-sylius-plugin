<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Application\Carrier\MappableService;
use Polkurier\SyliusPlugin\Application\Carrier\MappableServices;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShippingMethodMappingInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceNameLabels;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Shipping\Model\ShippingMethodInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.shipping_method_mapping" resource (ADR-0008, decisions 8 and
 * 11; ADR-0010, decision 2).
 *
 * The channel is a field: only channels with Polkurier settings are offered, and the lists of
 * shipping methods (the channel's own, not archived, not mapped yet) and of services (pickup point
 * and courier services MappableServices finds in the channel's stored carrier list snapshots) are rebuilt for the
 * submitted channel in PRE_SUBMIT. That makes the form work as a Live Component re-rendered on
 * every change and as a plain POST form without JavaScript. Codes are never typed in; channel and
 * shipping method are read-only once the mapping is saved, the service can be changed. Services are labelled with the
 * API name alone, plus the code only where one name stands for several codes (ServiceNameLabels).
 *
 * The hidden "version" field (OptimisticLockVersionType) carries the optimistic-lock version the form was opened
 * with (SEC-19): Doctrine compares it on update, so a save based on values another administrator has changed
 * meanwhile is refused instead of overwriting them.
 *
 * @internal
 */
final class ShippingMethodMappingType extends AbstractType
{
    /**
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $channelSettingsRepository source of the channels on offer
     * @param class-string                                                 $mappingClass              resource model class of the mapping, for the "not mapped yet" condition
     * @param class-string                                                 $shippingMethodClass       resource model class of Sylius shipping methods
     */
    public function __construct(
        private readonly MappableServices $mappableServices,
        private readonly ChannelSettingsRepositoryInterface $channelSettingsRepository,
        private readonly string $mappingClass,
        private readonly string $shippingMethodClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, ChannelInterface> $channels */
        $channels = [];
        /** @var array<string, MappableService> $services */
        $services = [];

        $builder
            ->add('version', OptimisticLockVersionType::class)
            ->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use (&$channels, &$services): void {
                $mapping = $event->getData();
                if (!$mapping instanceof ShippingMethodMappingInterface) {
                    throw new \LogicException('A shipping method mapping form needs a mapping.');
                }

                $channels = $this->channelsOnOffer($mapping);
                $channel = $mapping->getChannel();
                $services = $this->addChannelFields($event->getForm(), $mapping, $channels, $channel);
            })
            ->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use (&$channels, &$services): void {
                $mapping = $event->getForm()->getData();
                if (!$mapping instanceof ShippingMethodMappingInterface) {
                    return;
                }

                // A saved mapping keeps its channel whatever is submitted (the field is disabled).
                $channel = $mapping->getChannel();
                if (null === $mapping->getId()) {
                    $data = $event->getData();
                    $code = is_array($data) ? ($data['channel'] ?? null) : null;
                    $channel = is_string($code) ? ($channels[$code] ?? null) : null;
                }

                $services = $this->addChannelFields($event->getForm(), $mapping, $channels, $channel);
            })
            // Before validation (priority 0), so UniqueEntity and the entity see the chosen channel and service.
            ->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use (&$channels, &$services): void {
                $mapping = $event->getData();
                if (!$mapping instanceof ShippingMethodMappingInterface) {
                    return;
                }

                $channelCode = $event->getForm()->get('channel')->getData();
                if (null === $mapping->getId() && is_string($channelCode) && isset($channels[$channelCode])) {
                    $mapping->setChannel($channels[$channelCode]);
                }

                $code = $event->getForm()->get('serviceCode')->getData();
                if (is_string($code) && isset($services[$code])) {
                    // The kind comes from the server-side option, never from the request.
                    $mapping->assignService($code, $services[$code]->name, $services[$code]->requiresPoint);
                }
            }, 10);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->mappingClass,
            'constraints' => [new UniqueEntity(
                fields: ['channel', 'shippingMethod'],
                message: 'polkurier_sylius.shipping_method_mapping.unique',
                errorPath: 'shippingMethod',
            )],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_shipping_method_mapping';
    }

    /**
     * Channels with Polkurier settings by code (one query), plus the mapping's own channel so a saved
     * mapping always shows it.
     *
     * @return array<string, ChannelInterface>
     */
    private function channelsOnOffer(ShippingMethodMappingInterface $mapping): array
    {
        $channels = [];
        foreach ([...$this->channelSettingsRepository->findConfiguredChannels(), $mapping->getChannel()] as $channel) {
            if (null !== $channel && null !== $channel->getCode()) {
                $channels[$channel->getCode()] ??= $channel;
            }
        }

        return $channels;
    }

    /**
     * (Re)adds the channel, shipping method and service fields for the given channel.
     *
     * @param array<string, ChannelInterface> $channels channels on offer by code
     *
     * @return array<string, MappableService> services on offer, kept for POST_SUBMIT
     */
    private function addChannelFields(FormInterface $form, ShippingMethodMappingInterface $mapping, array $channels, ?ChannelInterface $channel): array
    {
        $persisted = null !== $mapping->getId();
        $channelCode = $channel?->getCode();
        $services = null === $channelCode ? [] : $this->mappableServices->forChannel($channelCode);
        $current = $mapping->getServiceCode();
        $labels = ServiceNameLabels::forList(array_map(static fn (MappableService $service): array => [$service->code, $service->name], array_values($services)));

        $form
            ->add('channel', ChoiceType::class, [
                'label' => 'sylius.ui.channel',
                'mapped' => false,
                'disabled' => $persisted,
                'choices' => array_combine(
                    array_map(static fn (ChannelInterface $item): string => sprintf('%s (%s)', $item->getName() ?? '', $item->getCode() ?? ''), $channels),
                    array_keys($channels),
                ),
                'data' => $channelCode,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                'constraints' => [new NotBlank(message: 'polkurier_sylius.shipping_method_mapping.channel_required')],
            ])
            ->add('shippingMethod', EntityType::class, [
                'class' => $this->shippingMethodClass,
                'label' => 'sylius.ui.shipping_method',
                'disabled' => $persisted,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_shipping_method',
                'choice_label' => static fn (ShippingMethodInterface $method): string => sprintf('%s (%s)', $method->getName() ?? '', $method->getCode() ?? ''),
                'query_builder' => fn (EntityRepository $repository): QueryBuilder => match (true) {
                    $persisted => $repository->createQueryBuilder('o')->andWhere('o = :method')->setParameter('method', $mapping->getShippingMethod()),
                    null === $channel => $repository->createQueryBuilder('o')->andWhere('1 = 0'),
                    default => $this->unmappedMethodsOfChannel($repository, $channel),
                },
                'constraints' => [new NotBlank(message: 'polkurier_sylius.shipping_method_mapping.shipping_method_required')],
            ])
            ->add('serviceCode', ChoiceType::class, [
                'label' => 'polkurier_sylius.ui.polkurier_service',
                'mapped' => false,
                'choices' => $this->serviceChoices($services),
                'choice_label' => static fn (string|int $code): string => $labels->label((string) $code, isset($services[$code]) ? $services[$code]->name : null),
                'data' => null !== $current && isset($services[$current]) ? $current : null,
                'placeholder' => 'polkurier_sylius.ui.choose_service',
                'help' => match (true) {
                    null === $channel => 'polkurier_sylius.ui.service_choose_channel_help',
                    [] === $services => 'polkurier_sylius.ui.service_none_help',
                    default => 'polkurier_sylius.ui.service_help',
                },
                'constraints' => [new NotBlank(message: 'polkurier_sylius.shipping_method_mapping.service_required')],
            ]);

        return $services;
    }

    /**
     * Services as choices in two groups, pickup point services first; an empty group is left out.
     *
     * @param array<string, MappableService> $services
     *
     * @return array<string, array<string, string>> group label => (service code => service code); options are keyed by
     *                                              code, so two services with the same name never collapse into one
     */
    private function serviceChoices(array $services): array
    {
        $groups = ['polkurier_sylius.ui.pickup_point_services' => [], 'polkurier_sylius.ui.courier_services' => []];
        foreach ($services as $service) {
            $group = $service->requiresPoint ? 'polkurier_sylius.ui.pickup_point_services' : 'polkurier_sylius.ui.courier_services';
            $groups[$group][$service->code] = $service->code;
        }

        return array_filter($groups, static fn (array $choices): bool => [] !== $choices);
    }

    /**
     * Shipping methods enabled in the channel, not archived and without a mapping in it; translations
     * are fetched in the same query so labels cause no query per method.
     *
     * @param EntityRepository<ShippingMethodInterface> $repository
     */
    private function unmappedMethodsOfChannel(EntityRepository $repository, ChannelInterface $channel): QueryBuilder
    {
        return $repository->createQueryBuilder('o')
            ->addSelect('translation')
            ->leftJoin('o.translations', 'translation')
            ->andWhere(':channel MEMBER OF o.channels')
            ->andWhere('o.archivedAt IS NULL')
            ->andWhere(sprintf('NOT EXISTS (SELECT mapping.id FROM %s mapping WHERE mapping.shippingMethod = o AND mapping.channel = :channel)', $this->mappingClass))
            ->setParameter('channel', $channel)
            ->orderBy('o.position', 'ASC');
    }
}
