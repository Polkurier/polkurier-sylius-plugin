<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\AutoShip;

/**
 * The fixed limits of the automatic "ship" of Sylius shipments (ADR-0034 M8).
 *
 * Application layer. Kept in code rather than in the installation config, like the limits of the status e-mails: they
 * protect customers from late shipping e-mails after a cron gap or a restored backup, and a shop has no reason to loosen
 * them. The store port uses eventSince(), so the in-memory and Doctrine stores apply the same window.
 *
 * @internal
 */
final class AutoShipPolicy
{
    /** An order created or a status changed longer ago never triggers the rule (M8, like the PrestaShop module). */
    public const MAX_EVENT_AGE_DAYS = 7;

    /** Shipments handled by one cron run at most (M8). */
    public const BATCH_LIMIT = 50;

    /** Seconds one cron run may spend shipping (M8). */
    public const TIME_LIMIT_SECONDS = 60;

    /** Failed ships in a row that end the cron run: the shop's listeners or the database are probably failing. */
    public const MAX_CONSECUTIVE_FAILURES = 3;

    private function __construct()
    {
    }

    /**
     * The oldest event (order creation or status change) that may still trigger the rule of a channel.
     *
     * @param \DateTimeImmutable      $now   current time
     * @param \DateTimeImmutable|null $since when the channel's rule was last changed; null = the channel never ships
     *
     * @return \DateTimeImmutable|null the later of $since and $now minus MAX_EVENT_AGE_DAYS; null when $since is null
     */
    public static function eventSince(\DateTimeImmutable $now, ?\DateTimeImmutable $since): ?\DateTimeImmutable
    {
        if (null === $since) {
            return null;
        }

        $fresh = $now->modify(sprintf('-%d days', self::MAX_EVENT_AGE_DAYS));

        return $since > $fresh ? $since : $fresh;
    }
}
