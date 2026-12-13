<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

/**
 * Outcome of one run of the customer status e-mails (ADR-0027 K11, K17), printed by `polkurier:shipments:sync-statuses`.
 *
 * Counters only: no order numbers and no addresses, so the command output and the log stay free of personal data.
 *
 * @internal
 */
final class StatusEmailRunReport
{
    /**
     * @param StatusEmailStop $stop          why the run ended
     * @param string          $correlationId correlation id of the run's log lines
     * @param int             $due           due e-mails found (with --dry-run: all of them, otherwise at most the batch)
     * @param int             $sent          e-mails handed to the mailer
     * @param int             $failed        sends that failed in this run
     * @param int             $skipped       entries closed without a send (no recipient, order gone)
     * @param int             $lost          claims lost to a concurrent run or to a status change in between
     */
    public function __construct(
        public readonly StatusEmailStop $stop,
        public readonly string $correlationId,
        public readonly int $due = 0,
        public readonly int $sent = 0,
        public readonly int $failed = 0,
        public readonly int $skipped = 0,
        public readonly int $lost = 0,
    ) {
    }
}
