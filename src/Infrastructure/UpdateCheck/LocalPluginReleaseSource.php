<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\UpdateCheck;

use Polkurier\SyliusPlugin\Application\Port\PluginReleaseSource;

/**
 * Release source of the `mock` transport: knows no releases and never touches the network (ADR-0023).
 *
 * The mock transport promises that nothing leaves the installation, so a development or demo shop must not
 * call Packagist either; with no published versions the update check simply reports nothing to update.
 *
 * @internal
 */
final class LocalPluginReleaseSource implements PluginReleaseSource
{
    /**
     * @return list<string> always empty
     */
    public function publishedVersions(): array
    {
        return [];
    }
}
