<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

use Polkurier\SyliusPlugin\Application\Port\InstalledPluginVersion;
use Polkurier\SyliusPlugin\Application\Port\PluginReleaseSource;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Tells whether a newer release of the plugin is published (ADR-0023).
 *
 * status() answers from local memory only and is what pages and diagnostics render, so a GET never waits for the
 * network. refresh() is the single place that reads the PluginReleaseSource: only when the check is enabled, the
 * installed version is a stable release and a read is due (REFRESH_AFTER_SECONDS after a successful read,
 * RETRY_AFTER_SECONDS after a failed or unfinished one). It is called by the LiveAction of the update notice after the
 * page has loaded, with the admin session already released.
 *
 * @internal
 */
final class CheckPluginUpdate
{
    /** A successful read is trusted this long. */
    public const REFRESH_AFTER_SECONDS = 12 * 3600;

    /** After a failed or unfinished read the next attempt waits this long. */
    public const RETRY_AFTER_SECONDS = 3600;

    /**
     * @param bool $enabled `polkurier_sylius.update_check.enabled`
     */
    public function __construct(
        private readonly UpdateCheckMemory $memory,
        private readonly PluginReleaseSource $source,
        private readonly InstalledPluginVersion $installedVersion,
        private readonly ClockInterface $clock,
        private readonly bool $enabled,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The update status from local memory; never reads the release source.
     */
    public function status(): PluginUpdateStatus
    {
        if (!$this->enabled) {
            return new PluginUpdateStatus(PluginUpdateState::Disabled);
        }

        $installed = $this->installed();
        if (null === $installed) {
            return new PluginUpdateStatus(PluginUpdateState::Undetermined);
        }

        $remembered = $this->memory->find();
        $latest = null === $remembered?->latest ? null : ReleaseVersion::fromString($remembered->latest);
        $state = match (true) {
            null === $remembered?->checkedAt, null === $latest => PluginUpdateState::Unknown,
            $latest->isNewerThan($installed) => PluginUpdateState::UpdateAvailable,
            default => PluginUpdateState::UpToDate,
        };

        return new PluginUpdateStatus($state, $installed, $latest, $remembered?->checkedAt, $this->isDue($remembered));
    }

    /**
     * Reads the published releases when a read is due, remembers the newest one and returns the resulting status.
     *
     * Does nothing more than status() when the check is disabled, the installed version is not comparable or the
     * remembered read is fresh. A failure of the source is logged with its short constant reason (never a response body) and keeps the last known
     * release; it never reaches the caller.
     */
    public function refresh(): PluginUpdateStatus
    {
        $status = $this->status();
        if (!$status->needsRefresh) {
            return $status;
        }

        $this->memory->recordAttempt();

        try {
            $this->memory->recordSuccess(ReleaseVersion::highestOf($this->source->publishedVersions()));
        } catch (ReleaseSourceUnavailable $error) {
            $this->logger->info('Could not read the published plugin releases.', ['reason' => $error->getMessage()]);
        }

        return $this->status();
    }

    private function installed(): ?ReleaseVersion
    {
        $version = $this->installedVersion->prettyVersion();

        return null === $version ? null : ReleaseVersion::fromString($version);
    }

    private function isDue(?RememberedRelease $remembered): bool
    {
        if (null === $remembered) {
            return true;
        }
        $now = $this->clock->now()->getTimestamp();

        return $remembered->lastAttemptSucceeded() && null !== $remembered->checkedAt
            ? $now - $remembered->checkedAt->getTimestamp() >= self::REFRESH_AFTER_SECONDS
            : $now - $remembered->attemptedAt->getTimestamp() >= self::RETRY_AFTER_SECONDS;
    }
}
