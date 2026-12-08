<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettings;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Sylius\Bundle\ChannelBundle\Form\Type\ChannelChoiceType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin form of the "polkurier_sylius.channel_settings" resource (ADR-0007).
 *
 * The channel is chosen once, on creation, and is read-only afterwards. Switching the active
 * environment to production is a second, explicit consent (decision 7): the confirmation checkbox
 * must be ticked on every switch and the production profile must be complete. The checkbox exists
 * only while the stored environment is not production, so its presence tells the template (and the
 * live form, ADR-0010 decision 5) that choosing production is a switch. Profiles are edited
 * through StoredApiProfileType, which encrypts entered tokens. The hidden "version" field
 * (OptimisticLockVersionType) carries the optimistic-lock version the form was opened with (SEC-07):
 * Doctrine compares it on update, so a save based on values changed meanwhile by another administrator
 * is refused instead of overwriting them.
 *
 * @internal
 */
final class ChannelSettingsType extends AbstractType
{
    /**
     * @param array{sandbox: string, production: string} $defaultUrls API URLs prefilled in new settings
     */
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly array $defaultUrls,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $initialEnvironment = ApiEnvironment::Sandbox;

        $builder
            ->add('activeEnvironment', EnumType::class, [
                'class' => ApiEnvironment::class,
                'label' => 'polkurier_sylius.ui.active_environment',
                'expanded' => true,
                'choice_label' => static fn (ApiEnvironment $environment): string => 'polkurier_sylius.ui.environment.' . $environment->value,
                'help' => 'polkurier_sylius.ui.active_environment_help',
                'constraints' => [new NotNull(message: 'polkurier_sylius.channel_settings.environment_required')],
                // A crafted submit without a choice must end as the field error above, not as a null passed
                // to the non-nullable entity setter (HTTP 500); the stored environment stays as it was.
                'setter' => static function (ChannelSettings $settings, ?ApiEnvironment $environment): void {
                    if (null !== $environment) {
                        $settings->setActiveEnvironment($environment);
                    }
                },
            ])
            ->add('sandboxProfile', StoredApiProfileType::class, [
                'label' => 'polkurier_sylius.ui.sandbox_profile',
                'help' => 'polkurier_sylius.ui.sandbox_profile_help',
            ])
            ->add('productionProfile', StoredApiProfileType::class, [
                'label' => 'polkurier_sylius.ui.production_profile',
            ])
            ->add('version', OptimisticLockVersionType::class, [
                'invalid_message' => 'polkurier_sylius.channel_settings.stale',
            ])
            ->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event) use (&$initialEnvironment): void {
                $settings = $event->getData();
                $persisted = $settings instanceof ChannelSettingsInterface && null !== $settings->getId();
                if ($persisted) {
                    $initialEnvironment = $settings->getActiveEnvironment();
                } elseif ($settings instanceof ChannelSettingsInterface) {
                    $this->prefillDefaultUrls($settings);
                }

                $form = $event->getForm();
                if (ApiEnvironment::Production !== $initialEnvironment) {
                    $form->add('confirmProduction', CheckboxType::class, [
                        'label' => 'polkurier_sylius.ui.confirm_production',
                        'mapped' => false,
                        'required' => false,
                    ]);
                }

                $form->add('channel', ChannelChoiceType::class, [
                    'label' => 'sylius.ui.channel',
                    'disabled' => $persisted,
                    'placeholder' => $persisted ? false : 'polkurier_sylius.ui.choose_channel',
                    'constraints' => [new NotNull(message: 'polkurier_sylius.channel_settings.channel_required')],
                ]);
            })
            ->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use (&$initialEnvironment): void {
                $this->guardProductionSwitch($event->getForm(), $initialEnvironment);
            });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ChannelSettings::class,
            'constraints' => [new UniqueEntity(
                fields: ['channel'],
                message: 'polkurier_sylius.channel_settings.channel_unique',
                errorPath: 'channel',
            )],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_channel_settings';
    }

    private function prefillDefaultUrls(ChannelSettingsInterface $settings): void
    {
        foreach (ApiEnvironment::cases() as $environment) {
            $profile = $settings->getProfile($environment);
            if (null === $profile->getApiUrl()) {
                $profile->setApiUrl($this->defaultUrls[$environment->value]);
            }
        }
    }

    private function guardProductionSwitch(FormInterface $form, ApiEnvironment $initialEnvironment): void
    {
        $settings = $form->getData();
        if (!$settings instanceof ChannelSettingsInterface || ApiEnvironment::Production !== $settings->getActiveEnvironment()) {
            return;
        }

        if (ApiEnvironment::Production !== $initialEnvironment && $form->has('confirmProduction') && true !== $form->get('confirmProduction')->getData()) {
            $form->get('confirmProduction')->addError($this->error('polkurier_sylius.channel_settings.production_not_confirmed'));
        }

        if (!$settings->getProductionProfile()->isComplete()) {
            $form->get('productionProfile')->addError($this->error('polkurier_sylius.channel_settings.production_profile_incomplete'));
        }
    }

    private function error(string $key): FormError
    {
        return new FormError($this->translator->trans($key, [], 'validators'), $key);
    }
}
