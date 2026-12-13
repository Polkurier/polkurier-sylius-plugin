<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Port\CustomerStatusMailer;
use Polkurier\SyliusPlugin\Sylius\Mailer\SyliusCustomerStatusMailer;

/*
 * Customer e-mail about the Polkurier status (ADR-0027 S4): the Sylius mailer adapter of the CustomerStatusMailer port.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.customer_status_mailer', SyliusCustomerStatusMailer::class)
        ->args([
            service('sylius.repository.order'),
            service('sylius.email_sender'),
            service('sylius.email_provider'),
        ]);
    $services->alias(CustomerStatusMailer::class, 'polkurier_sylius.customer_status_mailer');
};
