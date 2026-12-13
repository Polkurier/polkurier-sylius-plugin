<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

/**
 * The answer of CheckPluginUpdate, built from local memory only (ADR-0023).
 *
 * Rendered by the update notice on the shipment draft and integration health pages and by the `plugin.version`
 * diagnostic check. needsRefresh tells the page whether to trigger the one background read (the LiveAction of the
 * notice component); the read itself repeats every server-side condition, so a forged trigger costs nothing.
 *
 * @internal
 */
final readonly class PluginUpdateStatus
{
    /**
     * @param PluginUpdateState       $state        what can be told
     * @param ReleaseVersion|null     $installed    installed release, null when not comparable
     * @param ReleaseVersion|null     $latest       newest published stable release remembered, null when not known
     * @param \DateTimeImmutable|null $checkedAt    time of the last successful read of the published releases
     * @param bool                    $needsRefresh whether a read of the published releases is due now
     */
    public function __construct(
        public PluginUpdateState $state,
        public ?ReleaseVersion $installed = null,
        public ?ReleaseVersion $latest = null,
        public ?\DateTimeImmutable $checkedAt = null,
        public bool $needsRefresh = false,
    ) {
    }

    public function isUpdateAvailable(): bool
    {
        return PluginUpdateState::UpdateAvailable === $this->state;
    }
}
