<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

/**
 * The version of this plugin installed in the shop, as Composer reports it (ADR-0023).
 *
 * Read by CheckPluginUpdate to decide whether a published release is newer. The adapter returns null when the plugin
 * is the root package (its own development repository) or Composer does not know it; any other value is still
 * filtered by ReleaseVersion, so a branch or pre-release install never produces an update notice.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface InstalledPluginVersion
{
    /**
     * @return string|null Composer's pretty version of the installed plugin, or null when it is not an installed dependency
     */
    public function prettyVersion(): ?string;
}
