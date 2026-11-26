<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity;

use Sylius\Component\Channel\Model\ChannelInterface;

/**
 * A per-channel record of which exactly one per channel is the default (ADR-0011 D4, D5).
 *
 * The flag is stored as a nullable marker under a unique (channel, marker) index, so the database
 * rejects a second default in a channel; ChannelDefaultListener keeps the invariant when the admin
 * creates, edits or deletes records.
 *
 * @internal
 */
interface ChannelDefaultAwareInterface
{
    public function getChannel(): ?ChannelInterface;

    public function isDefault(): bool;

    public function setDefault(bool $default): void;
}
