<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Doctrine\DBAL\Connection;

/*
 * The one place that names the Doctrine entity manager and connection the plugin uses (audit ARCH-08): every other
 * definition refers to these two ids, so a different manager is a change of this file only. The plugin uses the
 * default entity manager; its connection is the same object as `doctrine.dbal.default_connection` in the default
 * setup. This is a seam, not a promise of multi-connection support.
 * Loaded by services.php through its `services/**` import.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->alias('polkurier_sylius.entity_manager', 'doctrine.orm.entity_manager')->private();

    $services->set('polkurier_sylius.connection', Connection::class)
        ->factory([service('polkurier_sylius.entity_manager'), 'getConnection'])
        ->private();
};
