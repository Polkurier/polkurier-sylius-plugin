<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\Doctor\RunDiagnostics;
use Polkurier\SyliusPlugin\Application\Health\BuildIntegrationHealthReport;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentAttentionCounts;
use Polkurier\SyliusPlugin\Application\Port\StatusSyncRunStore;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider\DoctrineShipmentAttentionCounts;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\IntegrationHealthAction;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Read model of the "Stan integracji" dashboard (R9 S4, ADR-0018): attention counters and the health report.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.shipment_attention_counts', DoctrineShipmentAttentionCounts::class)
        ->args([
            service('doctrine.dbal.default_connection'),
            // Overdue checks count the rows of the active transport only, the rows the status sync cron handles.
            $builder->getParameter('polkurier_sylius.simulated'),
        ]);
    $services->alias(ShipmentAttentionCounts::class, 'polkurier_sylius.shipment_attention_counts');

    $services->set(BuildIntegrationHealthReport::class)
        ->args([
            service(StatusSyncHealthCheck::class),
            service(StatusSyncRunStore::class),
            service(ShipmentAttentionCounts::class),
            service(ClockInterface::class),
            service('logger'),
            param('polkurier_sylius.default_urls'),
            // The guard exists on the http transport only; on mock there is no breaker to inspect.
            service('polkurier_sylius.api_guard')->nullOnInvalid(),
        ])
        ->tag('monolog.logger', ['channel' => 'polkurier']);

    $services->set(IntegrationHealthAction::class)
        ->args([
            service(BuildIntegrationHealthReport::class),
            service(RunDiagnostics::class),
            service('sylius.repository.channel'),
            service('polkurier_sylius.repository.channel_settings'),
            service(ConnectionCheckStore::class),
            service('twig'),
            param('polkurier_sylius.transport'),
        ])
        ->public()
        ->tag('controller.service_arguments');
};
