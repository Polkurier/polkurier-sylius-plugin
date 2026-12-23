<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Port\CustomerStatusMailer;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailBacklogReader;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailPolicy;
use Psr\Clock\ClockInterface;

/**
 * Checks that the customer status e-mails (ADR-0027) go out in time and are not given up in numbers (audit PROD-18).
 *
 * A warning is an e-mail still waiting after StatusSyncHealthCheck::STALE_AFTER_SECONDS (a dozen runs of the cron) or at
 * least GIVEN_UP_WARNING e-mails given up within RECENT_SECONDS; fewer given up ones (a wrong address, for example) and
 * those interrupted while sending are only numbers. An e-mail the shop disabled in `sylius_mailer` is a choice, not a fault.
 * Reports counters and one date, never an address or an order number; an unreadable log is an error row of
 * RunDiagnostics, never zero.
 *
 * @internal
 */
final class StatusEmailBacklogCheck implements DiagnosticCheck
{
    public const ID = 'status_email.backlog';

    /** Given up e-mails within RECENT_SECONDS from which the check warns. */
    public const GIVEN_UP_WARNING = 3;

    /** How long a given up e-mail is counted. */
    public const RECENT_SECONDS = 24 * 3600;

    public function __construct(
        private readonly StatusEmailBacklogReader $backlog,
        private readonly CustomerStatusMailer $mailer,
        private readonly ClockInterface $clock,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $backlog = $this->backlog->measure($this->clock->now(), StatusSyncHealthCheck::STALE_AFTER_SECONDS, self::RECENT_SECONDS);
        if (!$this->mailer->isEnabled()) {
            return [new CheckResult(self::ID, CheckStatus::Ok, sprintf(
                'The status e-mail is disabled in sylius_mailer; %d due status e-mails are not being sent.',
                $backlog->due,
            ))];
        }

        $problems = [];
        if ($backlog->overdue > 0) {
            $problems[] = sprintf(
                '%d status e-mails have waited more than %d hours (oldest status change %s); after %d hours they are no longer sent.',
                $backlog->overdue,
                StatusSyncHealthCheck::STALE_AFTER_SECONDS / 3600,
                $backlog->oldestChangeAt?->format('Y-m-d H:i:s') ?? 'unknown',
                StatusEmailPolicy::FRESHNESS_SECONDS / 3600,
            );
        }
        if ($backlog->givenUp >= self::GIVEN_UP_WARNING) {
            $problems[] = sprintf(
                '%d status e-mails were given up in the last %d hours after %d failed attempts each.',
                $backlog->givenUp,
                self::RECENT_SECONDS / 3600,
                StatusEmailPolicy::MAX_ATTEMPTS,
            );
        }
        if ([] !== $problems) {
            return [new CheckResult(self::ID, CheckStatus::Warning, implode(' ', $problems) . ' See the "polkurier" log channel and check the shop\'s mailer and that polkurier:shipments:sync-statuses runs.')];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf(
            '%d status e-mails are due; %d were given up in the last %d hours; %d were interrupted while sending.',
            $backlog->due,
            $backlog->givenUp,
            self::RECENT_SECONDS / 3600,
            $backlog->unsettled,
        ))];
    }
}
