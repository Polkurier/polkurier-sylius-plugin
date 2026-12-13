<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\UpdateCheck\ReleaseSourceUnavailable;

/**
 * Where the published versions of this plugin are read from (ADR-0023): Packagist under the http transport, a local
 * source without network traffic under mock.
 *
 * Called only by CheckPluginUpdate::refresh(), which throttles it to one read per installation and 12 hours (one hour
 * after a failure). The source is untrusted: the returned strings are filtered by ReleaseVersion before any use.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface PluginReleaseSource
{
    /**
     * The version strings of the published releases, in any order.
     *
     * @return list<string> raw, untrusted version strings; empty when nothing is published or known
     *
     * @throws ReleaseSourceUnavailable when the source cannot be read or answers in an unexpected shape
     */
    public function publishedVersions(): array;
}
