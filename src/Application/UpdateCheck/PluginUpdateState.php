<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

/**
 * What the admin can be told about a newer plugin release (ADR-0023).
 *
 * Only UpdateAvailable shows a notice; every other state is silent on the pages and only described in diagnostics.
 *
 * @internal
 */
enum PluginUpdateState: string
{
    /** `polkurier_sylius.update_check.enabled` is false. */
    case Disabled = 'disabled';

    /** The installed version is not a stable release (root package, branch, pre-release): nothing to compare. */
    case Undetermined = 'undetermined';

    /** No successful read of the published releases is remembered yet (or none of them is a stable release). */
    case Unknown = 'unknown';

    /** The installed release is the newest known one (or newer). */
    case UpToDate = 'up_to_date';

    /** A newer stable release is published. */
    case UpdateAvailable = 'update_available';
}
