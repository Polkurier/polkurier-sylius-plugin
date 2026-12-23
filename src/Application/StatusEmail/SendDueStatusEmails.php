<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\StatusEmail;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\CustomerStatusMailer;
use Polkurier\SyliusPlugin\Application\Port\StatusEmailStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * One pass of the customer e-mails about Polkurier shipment statuses (ADR-0027 K1, K8, K11).
 *
 * Application-layer use case that `polkurier:shipments:sync-statuses` runs after the status pass. It reads only the
 * database (StatusEmailStore) and the shop's mailer (CustomerStatusMailer); it never calls the Polkurier API and does not
 * depend on the transport. One run at a time (a non-blocking lock in the shared lock store); it lists at most
 * StatusEmailPolicy::BATCH_LIMIT due e-mails, oldest change first, and for each one:
 *  - claims it (the conditional INSERT of the store, invariant 10); a lost claim is counted and skipped;
 *  - sends it; a failure of the mailer or the template settles the entry as Failed (retried by a later run up to
 *    StatusEmailPolicy::MAX_ATTEMPTS), a missing recipient or order settles it as Skipped.
 * The run ends early after StatusEmailPolicy::MAX_CONSECUTIVE_FAILURES failures in a row or at the time limit. A failure
 * to record the outcome after a send is logged and never triggers a second send: the entry stays Sending, which is never
 * due again (K11). Finished runs prune the log by the retention cut-off (K15). Never throws; a database failure or an
 * unavailable lock store ends the run as StoreFailure. Logs (channel `polkurier`) carry counters, ids and status codes; never an address or a message
 * text, which may contain one.
 *
 * @internal
 */
final class SendDueStatusEmails
{
    /** Name of the lock that keeps runs from overlapping, in the shared lock store. */
    public const LOCK_NAME = 'polkurier_status_email_run';

    /** The run lock outlives the time limit by this much, to cover the last send. */
    public const LOCK_MARGIN_SECONDS = 300;

    public function __construct(
        private readonly StatusEmailStore $store,
        private readonly CustomerStatusMailer $mailer,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Sends the due e-mails once, within the limits, and reports what happened.
     *
     * @param string|null $channelCode only orders of this Sylius channel; null = every channel
     * @param bool        $dryRun      only count the due e-mails: no lock, no claim, no send
     *
     * @return StatusEmailRunReport why the run ended and its counters
     */
    public function __invoke(?string $channelCode = null, bool $dryRun = false): StatusEmailRunReport
    {
        $correlationId = CorrelationId::generate();

        if ($dryRun) {
            try {
                return new StatusEmailRunReport(StatusEmailStop::DryRun, $correlationId, $this->store->countDue($this->clock->now(), $channelCode));
            } catch (\Throwable $exception) {
                $this->logStoreFailure($correlationId, $exception);

                return new StatusEmailRunReport(StatusEmailStop::StoreFailure, $correlationId);
            }
        }

        if (!$this->mailer->isEnabled()) {
            $this->logger->info('Polkurier status e-mail run skipped: the e-mail is disabled in the shop.', ['correlation_id' => $correlationId]);

            return new StatusEmailRunReport(StatusEmailStop::MailerDisabled, $correlationId);
        }

        $lock = $this->lockFactory->createLock(self::LOCK_NAME, StatusEmailPolicy::TIME_LIMIT_SECONDS + self::LOCK_MARGIN_SECONDS, autoRelease: false);

        try {
            if (!$lock->acquire(false)) {
                $this->logger->info('Polkurier status e-mail run skipped: another run is in progress.', ['correlation_id' => $correlationId]);

                return new StatusEmailRunReport(StatusEmailStop::AlreadyRunning, $correlationId);
            }
        } catch (\Throwable $exception) {
            $this->logger->critical('Polkurier status e-mail run stopped: the lock store is unavailable.', [
                'correlation_id' => $correlationId,
                'exception_class' => get_debug_type($exception),
            ]);

            return new StatusEmailRunReport(StatusEmailStop::StoreFailure, $correlationId);
        }

        try {
            $report = $this->run($correlationId, $channelCode);
            $this->prune($correlationId);

            return $report;
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId);
        }
    }

    private function run(string $correlationId, ?string $channelCode): StatusEmailRunReport
    {
        $startedAt = $this->clock->now();
        $sent = $failed = $skipped = $lost = $consecutive = 0;
        $due = [];
        $stop = StatusEmailStop::Finished;

        try {
            $due = $this->store->due($startedAt, StatusEmailPolicy::BATCH_LIMIT, $channelCode);
            $handled = 0;
            foreach ($due as $email) {
                if ($this->elapsedSeconds($startedAt) >= StatusEmailPolicy::TIME_LIMIT_SECONDS) {
                    $stop = StatusEmailStop::TimeLimit;

                    break;
                }
                if (!$this->store->claim($email, $correlationId, $this->clock->now())) {
                    ++$lost;
                    ++$handled;

                    continue;
                }

                try {
                    $delivery = $this->mailer->send($email);
                } catch (\Throwable $exception) {
                    ++$failed;
                    ++$consecutive;
                    ++$handled;
                    $this->logger->warning('Polkurier status e-mail failed.', [
                        'correlation_id' => $correlationId,
                        'external_order_id' => $email->externalOrderId,
                        'status_code' => $email->status->value,
                        'attempts' => $email->attempts + 1,
                        'exception_class' => get_debug_type($exception),
                    ]);
                    $this->settle($email, StatusEmailState::Failed, $correlationId);
                    if ($consecutive >= StatusEmailPolicy::MAX_CONSECUTIVE_FAILURES) {
                        $stop = StatusEmailStop::ConsecutiveFailures;

                        break;
                    }

                    continue;
                }

                $consecutive = 0;
                ++$handled;
                if (StatusEmailDelivery::Sent === $delivery) {
                    ++$sent;
                    $this->settle($email, StatusEmailState::Sent, $correlationId);
                } else {
                    ++$skipped;
                    $this->settle($email, StatusEmailState::Skipped, $correlationId);
                }
            }

            if (StatusEmailStop::Finished === $stop && StatusEmailPolicy::BATCH_LIMIT === \count($due) && $handled === \count($due)) {
                $stop = StatusEmailStop::BatchLimit;
            }
        } catch (\Throwable $exception) {
            $this->logStoreFailure($correlationId, $exception);
            $stop = StatusEmailStop::StoreFailure;
        }

        $report = new StatusEmailRunReport($stop, $correlationId, \count($due), $sent, $failed, $skipped, $lost);
        $this->logger->info('Polkurier status e-mail run finished.', [
            'correlation_id' => $correlationId,
            'stop' => $stop->value,
            'due' => $report->due,
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            'lost' => $lost,
        ]);

        return $report;
    }

    /**
     * Records the outcome of a claimed e-mail. A failure is logged and swallowed: the e-mail was already handled, and
     * recording it again must never lead to a second send. The entry stays Sending and is never due again (K11).
     */
    private function settle(DueStatusEmail $email, StatusEmailState $state, string $correlationId): void
    {
        try {
            $this->store->settle($email, $state, $this->clock->now());
        } catch (\Throwable $exception) {
            $this->logger->error('Polkurier status e-mail outcome could not be recorded.', [
                'correlation_id' => $correlationId,
                'external_order_id' => $email->externalOrderId,
                'status_code' => $email->status->value,
                'exception_class' => get_debug_type($exception),
            ]);
        }
    }

    /** Deletes the log entries past retention (K15); a failure is logged and does not change the run's result. */
    private function prune(string $correlationId): void
    {
        try {
            $this->store->prune(StatusEmailPolicy::retainedAfter($this->clock->now()));
        } catch (\Throwable $exception) {
            $this->logger->error('Polkurier status e-mail log could not be pruned.', [
                'correlation_id' => $correlationId,
                'exception_class' => get_debug_type($exception),
            ]);
        }
    }

    private function logStoreFailure(string $correlationId, \Throwable $exception): void
    {
        $this->logger->critical('Polkurier status e-mail run stopped: the log could not be read or written.', [
            'correlation_id' => $correlationId,
            'exception_class' => get_debug_type($exception),
        ]);
    }

    private function elapsedSeconds(\DateTimeImmutable $startedAt): float
    {
        return (float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u');
    }
}
