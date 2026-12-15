<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Doctrine\ORM\Events;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Listener\DraftShipmentRowRemover;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/*
 * Deleting a Sylius shipment through the ORM also deletes its bare Polkurier draft (audit DB-02), while rows with an
 * order trace keep the RESTRICT key refusing the deletion (ADR-0013 D9). Loaded by services.php through its
 * `services/**` import.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set('polkurier_sylius.draft_shipment_row_remover', DraftShipmentRowRemover::class)
        ->tag('doctrine.event_listener', ['event' => Events::onFlush]);
};
