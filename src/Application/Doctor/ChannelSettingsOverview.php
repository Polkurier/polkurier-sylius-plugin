<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Read port over the stored Polkurier settings of every channel, for the diagnostics.
 *
 * Reads stored columns only: the token is never decrypted and no URL, login or ciphertext leaves the adapter, only
 * the API host. Implemented by the Doctrine adapter DoctrineChannelSettingsOverview.
 *
 * @internal
 */
interface ChannelSettingsOverview
{
    /**
     * @return list<ChannelSettingsRow> one entry per channel that has Polkurier settings, ordered by channel code
     */
    public function all(): array;
}
