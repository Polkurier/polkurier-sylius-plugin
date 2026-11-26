<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CodPaymentMethodInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.cod_payment_method" resource (ADR-0011, decision 6): marks one
 * Sylius payment method as cash on delivery in one channel.
 *
 * The channel is chosen first and the payment method list is rebuilt for it (PRE_SET_DATA and
 * PRE_SUBMIT) from the methods enabled in that channel, so the form works as a Live Component that
 * re-renders on a channel change and as a plain POST form without JavaScript. Because the choice
 * list is built per channel, a payment method of another channel is rejected as an invalid choice
 * on the server. A mapping has no editable fields, so the form only creates.
 *
 * @internal
 */
final class CodPaymentMethodType extends AbstractType
{
    /**
     * @param class-string<ChannelInterface>          $channelClass          resource model class of Sylius channels
     * @param class-string<PaymentMethodInterface>    $paymentMethodClass    resource model class of Sylius payment methods
     * @param class-string<CodPaymentMethodInterface> $codPaymentMethodClass resource model class of the mapping
     * @param ChannelRepositoryInterface<ChannelInterface> $channelRepository resolves the submitted channel id
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly string $paymentMethodClass,
        private readonly string $codPaymentMethodClass,
        private readonly ChannelRepositoryInterface $channelRepository,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'label' => 'sylius.ui.channel',
                'placeholder' => 'polkurier_sylius.ui.choose_channel',
                'choice_label' => static fn (ChannelInterface $channel): string => sprintf('%s (%s)', $channel->getName() ?? '', $channel->getCode() ?? ''),
                'constraints' => [new NotBlank(message: 'polkurier_sylius.cod_payment_method.channel_required')],
            ])
            ->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
                $mapping = $event->getData();
                $channel = $mapping instanceof CodPaymentMethodInterface ? $mapping->getChannel() : null;
                $this->addPaymentMethodField($event->getForm(), $channel);
            })
            ->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
                $data = $event->getData();
                $id = is_array($data) ? ($data['channel'] ?? null) : null;
                $channel = is_string($id) && ctype_digit($id) ? $this->channelRepository->find((int) $id) : null;
                $channel = $channel instanceof ChannelInterface ? $channel : null;
                $this->addPaymentMethodField($event->getForm(), $channel);
            });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->codPaymentMethodClass,
            'constraints' => [new UniqueEntity(
                fields: ['channel', 'paymentMethod'],
                message: 'polkurier_sylius.cod_payment_method.unique',
                errorPath: 'paymentMethod',
            )],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_cod_payment_method';
    }

    /**
     * (Re)adds the payment method field for the given channel; without a channel the list is empty.
     */
    private function addPaymentMethodField(FormInterface $form, ?ChannelInterface $channel): void
    {
        $form->add('paymentMethod', EntityType::class, [
            'class' => $this->paymentMethodClass,
            'label' => 'sylius.ui.payment_method',
            'placeholder' => 'polkurier_sylius.ui.choose_payment_method',
            'choice_label' => static fn (PaymentMethodInterface $method): string => sprintf('%s (%s)', $method->getName() ?? '', $method->getCode() ?? ''),
            'query_builder' => fn (EntityRepository $repository): QueryBuilder => null === $channel
                ? $repository->createQueryBuilder('o')->andWhere('1 = 0')
                : $this->enabledMethodsOfChannel($repository, $channel),
            'help' => null === $channel ? 'polkurier_sylius.ui.cod_payment_method_choose_channel_help' : null,
            'constraints' => [new NotBlank(message: 'polkurier_sylius.cod_payment_method.payment_method_required')],
        ]);
    }

    /**
     * Payment methods enabled in the channel; translations are fetched in the same query so labels
     * cause no query per method.
     *
     * @param EntityRepository<PaymentMethodInterface> $repository
     */
    private function enabledMethodsOfChannel(EntityRepository $repository, ChannelInterface $channel): QueryBuilder
    {
        return $repository->createQueryBuilder('o')
            ->addSelect('translation')
            ->leftJoin('o.translations', 'translation')
            ->andWhere(':channel MEMBER OF o.channels')
            ->andWhere('o.enabled = true')
            ->setParameter('channel', $channel)
            ->orderBy('o.position', 'ASC');
    }
}
