<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\CustomerStatusMailer;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Application\StatusEmail\SendDueStatusEmails;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Customer e-mail about the Polkurier shipment status (ADR-0027): the use case run by `polkurier:shipments:sync-statuses`.
 * The store and the mailer adapter are registered by their own files under the aliases of their ports.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.send_due_status_emails', SendDueStatusEmails::class)
        ->args([
            service(StatusEmailStore::class),
            service(CustomerStatusMailer::class),
            service($builder->getParameter('polkurier_sylius.rate_limit.lock_factory')),
            service(ClockInterface::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);
    $services->alias(SendDueStatusEmails::class, 'polkurier_sylius.send_due_status_emails');
};
