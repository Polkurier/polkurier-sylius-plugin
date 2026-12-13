<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

/**
 * The fixed limits of the customer status e-mails (ADR-0027 K10, K11, K15).
 *
 * Application layer. Kept in code rather than in the installation config (K17): they protect customers from late or
 * repeated e-mails, and a shop has no reason to loosen them. The store port uses the window helpers, so the in-memory and
 * Doctrine stores apply the same rule.
 *
 * @internal
 */
final class StatusEmailPolicy
{
    /** A status change observed longer ago is never e-mailed: protects after a mailer outage, a restored backup or a long cron gap (K10). */
    public const FRESHNESS_SECONDS = 172800;

    /** Orders submitted (or resolved) longer ago get no e-mails (K10). */
    public const MAX_ORDER_AGE_DAYS = 60;

    /** Sends of one pair of order and status, the first one included (K11). */
    public const MAX_ATTEMPTS = 3;

    /** Failed sends in a row that end the run (K11). */
    public const MAX_CONSECUTIVE_FAILURES = 3;

    /** E-mails handled by one run at most (K11). */
    public const BATCH_LIMIT = 100;

    /** Seconds one run may spend sending (K11). */
    public const TIME_LIMIT_SECONDS = 60;

    /** Log entries older than this are deleted at the end of each run (K15). */
    public const RETENTION_DAYS = 90;

    private function __construct()
    {
    }

    /**
     * The oldest status change that may still be e-mailed.
     *
     * @param \DateTimeImmutable      $now   current time
     * @param \DateTimeImmutable|null $since when the channel's status list was last changed (K9); null = the channel e-mails nothing
     *
     * @return \DateTimeImmutable|null the later of $since and $now minus FRESHNESS_SECONDS; null when $since is null
     */
    public static function changedSince(\DateTimeImmutable $now, ?\DateTimeImmutable $since): ?\DateTimeImmutable
    {
        if (null === $since) {
            return null;
        }
        $fresh = $now->modify(sprintf('-%d seconds', self::FRESHNESS_SECONDS));

        return $since > $fresh ? $since : $fresh;
    }

    /**
     * The oldest submission (or resolution) of a Polkurier order that may still be e-mailed about.
     *
     * @param \DateTimeImmutable $now current time
     *
     * @return \DateTimeImmutable $now minus MAX_ORDER_AGE_DAYS
     */
    public static function orderBornAfter(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', self::MAX_ORDER_AGE_DAYS));
    }

    /**
     * The cut-off of the log retention.
     *
     * @param \DateTimeImmutable $now current time
     *
     * @return \DateTimeImmutable $now minus RETENTION_DAYS
     */
    public static function retainedAfter(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', self::RETENTION_DAYS));
    }
}
