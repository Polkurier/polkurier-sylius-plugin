<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Sylius\Admin\Form\ExactValueFilterType;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter\ExactValueFilter;
use Polkurier\SyliusPlugin\Sylius\Admin\Grid\ShipmentAttemptGrid;

/*
 * Admin "Operation log" (R9 S3, ADR-0018): the read-only grid of Polkurier attempts and its exact-match filter.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(ShipmentAttemptGrid::class)
        ->args([param('sylius.model.channel.class')])
        ->autoconfigure();

    // Exact lookups of technical identifiers; rendered with the Sylius admin text filter template.
    $services->set(ExactValueFilter::class)
        ->tag('sylius.grid_filter', [
            'type' => ExactValueFilter::TYPE,
            'form_type' => ExactValueFilterType::class,
            'template' => '@SyliusAdmin/shared/grid/filter/string.html.twig',
        ]);
};
