<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Polkurier\SyliusPlugin\Application\UpdateCheck\CheckPluginUpdate;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component\PluginUpdateNoticeComponent;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;

/*
 * Admin notice of a newer plugin release (ADR-0023) on the shipment draft and integration health pages. Rendering reads
 * the remembered status only; the release source is read by the component's LiveAction after the page has loaded.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('polkurier_sylius.twig.component.plugin_update_notice', PluginUpdateNoticeComponent::class)
        ->args([
            service(CheckPluginUpdate::class),
            service(AdminRequestGuard::class),
            service(LiveSessionRelease::class),
        ])
        ->tag('sylius.live_component.admin', [
            'key' => 'polkurier_sylius_admin:plugin_update_notice',
            'template' => '@PolkurierSyliusPlugin/admin/shared/component/plugin_update_notice.html.twig',
        ]);
};
