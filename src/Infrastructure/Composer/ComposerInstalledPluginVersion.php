<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Composer;

use Composer\InstalledVersions;
use Polkurier\SyliusPlugin\Application\Port\InstalledPluginVersion;

/**
 * Reads the installed version of this plugin from Composer's runtime metadata (ADR-0023).
 *
 * Infrastructure adapter of the InstalledPluginVersion port, used by the update check. In the plugin's own
 * development repository the plugin is the root package and Composer reports a placeholder version, so there
 * is no real installed version and the update check stays silent. The static helper is shared with the SDK
 * factory, which sends the version in its User-Agent and needs the raw value.
 *
 * @internal
 */
final class ComposerInstalledPluginVersion implements InstalledPluginVersion
{
    public const PACKAGE = 'polkurier/sylius-plugin';

    /**
     * The Composer pretty version of the plugin as installed, even for the root package (placeholder included).
     *
     * @return string the pretty version, or "unknown" when Composer does not know the package
     */
    public static function rawPrettyVersion(): string
    {
        try {
            return InstalledVersions::getPrettyVersion(self::PACKAGE) ?? 'unknown';
        } catch (\OutOfBoundsException) {
            return 'unknown';
        }
    }

    /**
     * The version of the plugin installed as a dependency of the shop.
     *
     * @return string|null null in the plugin's own development repository (root package) or when the package is not installed
     */
    public function prettyVersion(): ?string
    {
        try {
            if (self::PACKAGE === (InstalledVersions::getRootPackage()['name'])) {
                return null;
            }

            return InstalledVersions::getPrettyVersion(self::PACKAGE);
        } catch (\OutOfBoundsException) {
            return null;
        }
    }
}
