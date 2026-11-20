<?php

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return static function (ContainerConfigurator $container) {
    $services = $container->services();
    $container->import('services/**');
    $services->set(\Polkurier\SyliusPlugin\Controller\GreetingController::class)
        ->public()
        ->autowire()
        ->autoconfigure();
};
