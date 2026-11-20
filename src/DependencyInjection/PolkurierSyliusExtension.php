<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\DependencyInjection;

use Sylius\Bundle\CoreBundle\DependencyInjection\PrependDoctrineMigrationsTrait;
use Sylius\Bundle\ResourceBundle\DependencyInjection\Extension\AbstractResourceExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

final class PolkurierSyliusExtension extends AbstractResourceExtension implements PrependExtensionInterface
{
    use PrependDoctrineMigrationsTrait;

    /**
     * Registers the plugin services and wires exactly one Polkurier transport.
     *
     * The `mock` transport (default) registers no HTTP client at all, so a misconfigured installation
     * cannot reach the API by accident; the `http` transport loads the SDK adapter stack with the
     * configured timeouts, host allowlist and rate-limit stores.
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        /** @var array{transport: string, timeouts: array{connect: float, total: float}, rate_limit: array{limit: int, interval: int, cache_pool: string, lock_factory: string}, default_urls: array{sandbox: string, production: string}, additional_allowed_hosts: list<string>, allow_insecure_http: bool} $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        $container->setParameter('polkurier_sylius.transport', $config['transport']);
        $container->setParameter('polkurier_sylius.timeouts.connect', $config['timeouts']['connect']);
        $container->setParameter('polkurier_sylius.timeouts.total', $config['timeouts']['total']);
        $container->setParameter('polkurier_sylius.rate_limit.limit', $config['rate_limit']['limit']);
        $container->setParameter('polkurier_sylius.rate_limit.interval', $config['rate_limit']['interval']);
        $container->setParameter('polkurier_sylius.rate_limit.cache_pool', $config['rate_limit']['cache_pool']);
        $container->setParameter('polkurier_sylius.rate_limit.lock_factory', $config['rate_limit']['lock_factory']);
        $container->setParameter('polkurier_sylius.default_urls', $config['default_urls']);
        $container->setParameter('polkurier_sylius.additional_allowed_hosts', $config['additional_allowed_hosts']);
        $container->setParameter('polkurier_sylius.allow_insecure_http', $config['allow_insecure_http']);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.php');
        $loader->load(sprintf('transport/%s.php', $config['transport']));
    }

    public function prepend(ContainerBuilder $container): void
    {
        $this->prependDoctrineMigrations($container);
    }

    protected function getMigrationsNamespace(): string
    {
        return 'DoctrineMigrations';
    }

    protected function getMigrationsDirectory(): string
    {
        return '@PolkurierSyliusPlugin/src/Migrations';
    }

    protected function getNamespacesOfMigrationsExecutedBefore(): array
    {
        return [
            'Sylius\Bundle\CoreBundle\Migrations',
        ];
    }
}
