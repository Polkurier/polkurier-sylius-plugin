<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\ValidBankAccount;
use Sylius\Component\Channel\Model\ChannelInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Admin form of the "polkurier_sylius.bank_account" resource (ADR-0011 D6, D7): a cash on delivery
 * payout account of a channel.
 *
 * The content rule (the number must be a valid Polish NRB or IBAN) is the domain rule, applied by
 * the ValidBankAccount class constraint so the form and the shipment draft cannot disagree. The
 * channel is chosen when the account is created and read-only afterwards.
 *
 * The hidden "version" field (OptimisticLockVersionType) carries the optimistic-lock version the form was opened
 * with (SEC-19): Doctrine compares it on update, so a save based on values another administrator has changed
 * meanwhile is refused instead of overwriting them.
 *
 * @internal
 */
final class BankAccountType extends AbstractType
{
    /**
     * @param class-string<ChannelInterface>     $channelClass     resource model class of Sylius channels
     * @param class-string<BankAccountInterface> $bankAccountClass resource model class of the bank account
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly string $bankAccountClass,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $account = $builder->getData();
        $persisted = $account instanceof BankAccountInterface && null !== $account->getId();

        $builder
            ->add('version', OptimisticLockVersionType::class)
            ->add('channel', EntityType::class, [
                'class' => $this->channelClass,
                'label' => 'sylius.ui.channel',
                'disabled' => $persisted,
                'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                'choice_label' => static fn (ChannelInterface $channel): string => sprintf('%s (%s)', $channel->getName() ?? '', $channel->getCode() ?? ''),
                'constraints' => [new NotBlank(message: 'polkurier_sylius.bank_account.channel_required')],
            ])
            ->add('name', TextType::class, [
                'label' => 'polkurier_sylius.form.bank_account.name',
                'help' => 'polkurier_sylius.form.bank_account.name_help',
                'constraints' => [
                    new NotBlank(message: 'polkurier_sylius.bank_account.name_required'),
                    new Length(max: 64, maxMessage: 'polkurier_sylius.bank_account.too_long'),
                ],
            ])
            ->add('number', TextType::class, [
                'label' => 'polkurier_sylius.form.bank_account.number',
                'help' => 'polkurier_sylius.form.bank_account.number_help',
                'required' => false,
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('default', CheckboxType::class, [
                'label' => 'polkurier_sylius.form.bank_account.default',
                'required' => false,
                'help' => 'polkurier_sylius.form.bank_account.default_help',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => $this->bankAccountClass,
            'constraints' => [
                new UniqueEntity(fields: ['channel', 'name'], message: 'polkurier_sylius.bank_account.unique', errorPath: 'name'),
                new ValidBankAccount(),
            ],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_bank_account';
    }
}
