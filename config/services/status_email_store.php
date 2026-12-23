<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\StatusEmailBacklogReader;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineStatusEmailStore;

/*
 * Customer status e-mails (ADR-0027): the log and the "which e-mails are due" query. Database only, no API call.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.status_email_store', DoctrineStatusEmailStore::class)
        ->args([service('polkurier_sylius.connection')]);
    $services->alias(StatusEmailStore::class, 'polkurier_sylius.status_email_store');
    $services->alias(StatusEmailBacklogReader::class, 'polkurier_sylius.status_email_store');
};
