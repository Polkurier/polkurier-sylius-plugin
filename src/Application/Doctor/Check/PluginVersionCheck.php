<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\UpdateCheck\CheckPluginUpdate;
use Polkurier\SyliusPlugin\Application\UpdateCheck\PluginUpdateState;

/**
 * Reports the installed plugin release and whether a newer one is known (ADR-0023).
 *
 * Reads CheckPluginUpdate::status() only, i.e. the remembered result of the last read of the published releases, so
 * the check stays offline like every other diagnostic check; the release source is read by the admin update notice.
 * Always ok: an outdated plugin is information for the administrator, not a broken configuration.
 *
 * @internal
 */
final class PluginVersionCheck implements DiagnosticCheck
{
    public const ID = 'plugin.version';

    public function __construct(private readonly CheckPluginUpdate $checkPluginUpdate)
    {
    }

    public function run(bool $requireSharedStores): array
    {
        $status = $this->checkPluginUpdate->status();

        $message = match ($status->state) {
            PluginUpdateState::Disabled => 'Update check disabled (polkurier_sylius.update_check.enabled is false).',
            PluginUpdateState::Undetermined => 'Installed version undetermined: installed from a branch or development checkout, so no release is compared.',
            PluginUpdateState::Unknown => \sprintf('Installed version %s; no published release read yet.', $status->installed),
            PluginUpdateState::UpToDate => \sprintf('Installed version %s is up to date.', $status->installed),
            PluginUpdateState::UpdateAvailable => \sprintf('Newer release %s available (installed %s): composer update polkurier/sylius-plugin', $status->latest, $status->installed),
        };

        return [new CheckResult(self::ID, CheckStatus::Ok, $message)];
    }
}
