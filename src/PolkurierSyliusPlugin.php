<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Sylius\Bundle\CoreBundle\Application\SyliusPluginTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class PolkurierSyliusPlugin extends Bundle
{
    use SyliusPluginTrait;

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    /**
     * Registers the XML Doctrine mapping of the plugin's persistence entities.
     *
     * The files live in config/persistence, not config/doctrine: DoctrineBundle auto-mapping binds
     * a bundle's config/doctrine directory to the <bundle namespace>\Entity namespace.
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(DoctrineOrmMappingsPass::createXmlMappingDriver([
            $this->getPath() . '/config/persistence' => 'Polkurier\\SyliusPlugin\\Infrastructure\\Persistence\\Entity',
        ]));
    }
}
