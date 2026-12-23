<?php

declare(strict_types=1);

use Polkurier\SyliusPlugin\Application\Credentials\RotateEncryptionKey;
use Polkurier\SyliusPlugin\Application\Port\StoredTokenStore;
use Polkurier\SyliusPlugin\Application\Port\TokenCipher;
use Polkurier\SyliusPlugin\Application\Port\TokenCipherFactory;
use Polkurier\SyliusPlugin\Infrastructure\Encryption\SyliusTokenCipherFactory;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineStoredTokenStore;
use Polkurier\SyliusPlugin\Sylius\Console\RotateEncryptionKeyCommand;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Encryption key rotation `polkurier:encryption:rotate-key` (R10 S7, ADR-0019 D8): the stored-token store (also read by
 * the token readability check of polkurier:diagnose), the cipher factory for the new key file, the use case and the command.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.stored_token_store', DoctrineStoredTokenStore::class)
        ->args([
            service('polkurier_sylius.entity_manager'),
            param('polkurier_sylius.model.channel_settings.class'),
        ]);
    $services->alias(StoredTokenStore::class, 'polkurier_sylius.stored_token_store');

    $services->set('polkurier_sylius.token_cipher_factory', SyliusTokenCipherFactory::class);
    $services->alias(TokenCipherFactory::class, 'polkurier_sylius.token_cipher_factory');

    $services->set(RotateEncryptionKey::class)
        ->args([
            service(TokenCipher::class),
            service(TokenCipherFactory::class),
            service(StoredTokenStore::class),
            service('logger'),
            '$currentKeyPath' => param('polkurier_sylius.encryption.key_path'),
            // Null when Sylius payment encryption has no key path; only used to warn that the key is shared.
            '$paymentKeyPath' => '%env(default::resolve:SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH)%',
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(RotateEncryptionKeyCommand::class)
        ->args([service(RotateEncryptionKey::class)])
        ->tag('console.command');
};
