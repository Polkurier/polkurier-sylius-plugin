<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form;

use Polkurier\SyliusPlugin\Application\Port\Exception\TokenCipherException;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\StoredApiProfile;
use Polkurier\SyliusPlugin\Sylius\Admin\Validator\AllowedApiUrl;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One environment's profile in the channel settings form (ADR-0007, decision 3).
 *
 * The token field is a password input that is never filled: left empty it keeps the stored token,
 * filled it replaces it, and the removal checkbox deletes it. The entered token is encrypted here,
 * right after submission, so only ciphertext ever reaches the entity; when encryption is impossible
 * (no key) the form gets an error and nothing is saved. A stored token is bound to the origin and
 * login it was saved with: changing either requires a new token in the same submit (or removing it),
 * so an old token is never sent to a new host or used with another login. A profile with a login or token must be
 * complete; a URL alone (prefilled default) leaves the profile unconfigured.
 *
 * @internal
 */
final class StoredApiProfileType extends AbstractType
{
    public function __construct(
        private readonly TokenCipher $tokenCipher,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Connection data as stored before this submit; per form instance, filled while the form is built from the entity.
        $stored = new \stdClass();
        $stored->origin = null;
        $stored->login = null;
        $stored->hasToken = false;

        $builder
            ->addEventListener(FormEvents::POST_SET_DATA, static function (FormEvent $event) use ($stored): void {
                $profile = $event->getData();
                if ($profile instanceof StoredApiProfile) {
                    $stored->origin = self::originKey($profile->getApiUrl());
                    $stored->login = $profile->getLogin();
                    $stored->hasToken = $profile->hasToken();
                }
            })
            ->add('apiUrl', TextType::class, [
                'label' => 'polkurier_sylius.ui.api_url',
                'required' => false,
                'constraints' => [new Length(max: 255), new AllowedApiUrl()],
                'attr' => ['inputmode' => 'url', 'autocomplete' => 'off'],
            ])
            ->add('login', TextType::class, [
                'label' => 'polkurier_sylius.ui.login',
                'required' => false,
                'constraints' => [new Length(max: 255)],
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('plainToken', PasswordType::class, [
                'label' => 'polkurier_sylius.ui.token',
                'mapped' => false,
                'required' => false,
                'always_empty' => true,
                'help' => 'polkurier_sylius.ui.token_help',
                'attr' => ['autocomplete' => 'new-password'],
            ])
            ->add('removeToken', CheckboxType::class, [
                'label' => 'polkurier_sylius.ui.remove_token',
                'mapped' => false,
                'required' => false,
            ])
            // Before the validation listener (priority 0), so completeness sees the entered token.
            ->addEventListener(FormEvents::POST_SUBMIT, fn (FormEvent $event) => $this->applyToken($event, $stored), 1);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => StoredApiProfile::class,
            'constraints' => [new Callback(self::validateCompleteness(...))],
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'polkurier_sylius_stored_api_profile';
    }

    private function applyToken(FormEvent $event, \stdClass $stored): void
    {
        $form = $event->getForm();
        $profile = $form->getData();
        if (!$profile instanceof StoredApiProfile) {
            return;
        }

        $plainToken = $form->get('plainToken')->getData();
        $plainToken = \is_string($plainToken) ? trim($plainToken) : '';

        if ('' !== $plainToken) {
            try {
                $profile->setEncryptedToken($this->tokenCipher->encrypt($plainToken));
            } catch (TokenCipherException) {
                $form->get('plainToken')->addError(new FormError(
                    $this->translator->trans('polkurier_sylius.token.cannot_encrypt', [], 'validators'),
                ));
            }

            return;
        }

        if (true === $form->get('removeToken')->getData()) {
            $profile->setEncryptedToken(null);

            return;
        }

        if ($stored->hasToken && ($stored->origin !== self::originKey($profile->getApiUrl()) || $stored->login !== $profile->getLogin())) {
            $form->get('plainToken')->addError(new FormError(
                $this->translator->trans('polkurier_sylius.token.reenter_after_change', [], 'validators'),
            ));
        }
    }

    /** Destination identity of a URL: its origin when structurally valid, else the trimmed text, so any change is noticed. */
    private static function originKey(?string $apiUrl): ?string
    {
        return null === $apiUrl ? null : (ApiUrl::originOf($apiUrl) ?? $apiUrl);
    }

    private static function validateCompleteness(mixed $profile, ExecutionContextInterface $context): void
    {
        if (!$profile instanceof StoredApiProfile || $profile->isComplete()) {
            return;
        }

        // A URL alone (prefilled from default_urls) is an unconfigured profile, not an incomplete one.
        if (null !== $profile->getLogin() || $profile->hasToken()) {
            $context->buildViolation('polkurier_sylius.profile.incomplete')->addViolation();
        }
    }
}
