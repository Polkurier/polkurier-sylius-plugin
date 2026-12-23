<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Console;

use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipRunReport;
use Polkurier\SyliusPlugin\Application\AutoShip\AutoShipStop;
use Polkurier\SyliusPlugin\Application\Port\ApiHostGuardInspector;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncRunReport;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncStop;
use Polkurier\SyliusPlugin\Application\Status\SyncDueShipmentStatuses;
use Polkurier\SyliusPlugin\Application\StatusEmail\SendDueStatusEmails;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailRunReport;
use Polkurier\SyliusPlugin\Application\StatusEmail\StatusEmailStop;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console entry point of the automatic status checks of created Polkurier orders (R8 S5, ADR-0016 Q3).
 *
 * Thin Sylius-side adapter: validates the options, runs SyncDueShipmentStatuses once and prints its counters. Meant
 * for a cron entry every 15 minutes; a run that finds another one in progress ends at once. Takes no URL, path or
 * credential: every call goes to the host of the channel's profile, through the same guards as the admin. The output
 * holds counters, channel codes, environments and API hosts only; for a host the run stopped it also shows how long the
 * rate-limit guard keeps blocking it (ApiHostGuardInspector, read-only; absent on the mock transport). Exit code: 0 for
 * every normal end (also a time limit, a disabled sync, a run already in progress or failed checks that stopped
 * nothing), 1 when the due orders could not be read or a result of a status check or the run lock could not be stored,
 * 2 for invalid options, 3 for a degraded run, so a cron monitor can alert on it: a host or a profile was stopped, or a phase after the checks was cut short by a brake
 * (AutoShipRunReport::isDegraded(), StatusEmailRunReport::isDegraded()). 1 takes precedence over 3.
 *
 * After the status checks the same run sends the customer e-mails about status changes that are due (ADR-0027 K1, K8):
 * also when the status sync is disabled, but not when another run holds the lock or the store failed. Single failed
 * sends do not change the exit code; a phase stopped by a store failure or by failures in a row ends it with 3 (also
 * with --dry-run when the store cannot be read). --dry-run only counts them and --channel narrows them too. Their output
 * holds counters only, never an address.
 *
 * Between the two the run applies the channels' order state rules (ADR-0034 M7): it marks as shipped the Sylius shipments
 * whose Polkurier order met the rule (bulk creation, status changes, earlier failures), with the same conditions as the
 * e-mails. It never calls the API; single failed ships do not change the exit code, a phase stopped by a store failure,
 * an unusable shipper or failures in a row ends the run with 3. --dry-run only counts them and --channel narrows them,
 * --environment does not. Its output holds counters only.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Checks the status of created Polkurier orders whose automatic check is due.')]
final class SyncShipmentStatusesCommand extends Command
{
    public const NAME = 'polkurier:shipments:sync-statuses';

    /**
     * Exit code of a degraded run: a host was stopped (429 or a series of failures) or a profile (authentication), or
     * the order state rules or the customer e-mails were cut short by a brake.
     */
    public const EXIT_DEGRADED = 3;

    /** Upper bounds of the options, so a typo cannot start a run of hours. */
    private const MAX_LIMIT = 1000;

    private const MAX_TIME_LIMIT = 3600;

    public function __construct(
        private readonly SyncDueShipmentStatuses $sync,
        private readonly ?ApiHostGuardInspector $guard = null,
        private readonly ?SendDueStatusEmails $emails = null,
        private readonly ?ApplyShipRule $autoShip = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, sprintf('Due orders to check in this run (1-%d); default: status_sync.batch_limit.', self::MAX_LIMIT))
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, sprintf('Seconds after which the run stops (1-%d); default: status_sync.time_limit.', self::MAX_TIME_LIMIT))
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count the due orders per channel and environment; no API call, no write.')
            ->addOption('channel', null, InputOption::VALUE_REQUIRED, 'Only orders of this Sylius channel code.')
            ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'Only orders created in this environment: sandbox or production.')
            ->setHelp(<<<'HELP'
                Run it from cron, e.g. every 15 minutes:

                  */15 * * * * php bin/console polkurier:shipments:sync-statuses --no-interaction

                Each order is checked at most hourly (less often as it ages) until it is cancelled, 45 days old, or delivered
                and confirmed by two more checks (24 h and 72 h later).

                After the checks the run marks as shipped the Sylius shipments that meet the channel's order state rule,
                then sends the customer e-mails about status changes that are due (both chosen per channel in the
                shipping defaults).

                Exit code: 0 for a normal end (single failed checks, ships or e-mails included), 1 when the due orders could
                not be read, a result of a status check could not be stored or the lock store is unavailable, 2 for
                invalid options, 3 for a degraded run: a host or a profile was stopped (rate limit, a series of failures or an authentication failure), the order state rules stopped (unreadable
                shipments, unusable shipper or failures in a row) or the customer e-mails stopped (e-mail log failure or
                failures in a row).
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $limit = self::intOption($input, 'limit', self::MAX_LIMIT);
            $timeLimit = self::intOption($input, 'time-limit', self::MAX_TIME_LIMIT);
            $environment = self::environmentOption($input);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }
        $channel = $input->getOption('channel');
        $channel = \is_string($channel) && '' !== $channel ? $channel : null;
        $dryRun = (bool) $input->getOption('dry-run');

        $report = ($this->sync)($limit, $timeLimit, $dryRun, $channel, $environment);
        $this->print($io, $report);
        $followUps = !\in_array($report->stop, [StatusSyncStop::StoreFailure, StatusSyncStop::AlreadyRunning], true);
        $degraded = $report->isDegraded();
        if (null !== $this->autoShip && $followUps) {
            $autoShipReport = ($this->autoShip)($channel, $dryRun);
            $this->printAutoShip($io, $autoShipReport);
            $degraded = $degraded || $autoShipReport->isDegraded();
        }
        if (null !== $this->emails && $followUps) {
            $emailReport = ($this->emails)($channel, $dryRun);
            $this->printEmails($io, $emailReport);
            $degraded = $degraded || $emailReport->isDegraded();
        }

        return match (true) {
            StatusSyncStop::StoreFailure === $report->stop => Command::FAILURE,
            $degraded => self::EXIT_DEGRADED,
            default => Command::SUCCESS,
        };
    }

    private function print(SymfonyStyle $io, StatusSyncRunReport $report): void
    {
        $mode = $report->simulated ? 'mock transport, simulated orders only' : 'http transport';
        match ($report->stop) {
            StatusSyncStop::Disabled => $io->note('Status sync is disabled (polkurier_sylius.status_sync.enabled: false).'),
            StatusSyncStop::AlreadyRunning => $io->note('Another status sync run is in progress; nothing to do.'),
            default => null,
        };
        if (\in_array($report->stop, [StatusSyncStop::Disabled, StatusSyncStop::AlreadyRunning], true)) {
            return;
        }

        if ([] !== $report->dueByProfile) {
            $io->table(['Channel / environment', 'Due'], array_map(
                static fn (string $profile, int $count): array => [$profile, $count],
                array_keys($report->dueByProfile),
                array_values($report->dueByProfile),
            ));
        }
        if (StatusSyncStop::DryRun === $report->stop) {
            $io->success(sprintf('Dry run (%s): %d due order(s); nothing was called or written.', $mode, $report->due));

            return;
        }

        $io->definitionList(
            ['Due' => (string) $report->due],
            ['Checked' => (string) $report->checked],
            ['Status changed' => (string) $report->changed],
            ['Waybill filled' => (string) $report->waybillsFilled],
            ['Failed' => (string) $report->failed],
            ['Skipped' => (string) $report->skipped],
            ['Not reached' => (string) $report->notReached()],
        );
        foreach ($report->stoppedHosts as $host => $failure) {
            $io->warning(sprintf('Stopped calling %s for this run (%s).', $host, $failure) . $this->guardNote($host));
        }
        foreach ($report->stoppedProfiles as $profile) {
            $io->warning(sprintf('Stopped checking %s for this run: authentication failed. Check the channel\'s API credentials.', $profile));
        }

        $summary = sprintf('Run %s (%s): %s.', $report->correlationId, $mode, $report->stop->value);
        if (StatusSyncStop::StoreFailure === $report->stop) {
            $io->error($summary . ' The due orders could not be read, a result could not be stored or the lock store is unavailable; see the "polkurier" log channel.');

            return;
        }
        if ($report->isDegraded()) {
            $io->warning($summary . ' The run was degraded: exit code ' . self::EXIT_DEGRADED . '.');

            return;
        }
        $io->success($summary);
    }

    /** The order state rule part of the run (ADR-0034): counters and the stop reason, never an order number. */
    private function printAutoShip(SymfonyStyle $io, AutoShipRunReport $report): void
    {
        $io->section('Order state rules');
        match ($report->stop) {
            AutoShipStop::DryRun => $io->text(sprintf('Dry run: %d Sylius shipment(s) due to be marked as shipped; nothing was changed.', $report->due)),
            AutoShipStop::AlreadyRunning => $io->text('Another run is applying the order state rules; nothing to do.'),
            default => $io->definitionList(
                ['Due' => (string) $report->due],
                ['Shipped' => (string) $report->shipped],
                ['Refused by Sylius' => (string) $report->refused],
                ['Busy' => (string) $report->busy],
                ['Failed' => (string) $report->failed],
                ['E-mail failed' => (string) $report->emailFailed],
            ),
        };
        if (\in_array($report->stop, [AutoShipStop::DryRun, AutoShipStop::AlreadyRunning], true)) {
            return;
        }

        $summary = sprintf('Order state rules %s: %s.', $report->correlationId, $report->stop->value);
        match ($report->stop) {
            AutoShipStop::StoreFailure => $io->warning($summary . ' The due shipments could not be read or the lock store is unavailable; see the "polkurier" log channel.'),
            AutoShipStop::ConsecutiveFailures, AutoShipStop::ShipperUnusable => $io->warning($summary . ' Marking shipments as shipped failed; see the "polkurier" log channel.'),
            default => $io->text($summary),
        };
    }

    /** The customer e-mail part of the run (ADR-0027): counters and the stop reason, never an address. */
    private function printEmails(SymfonyStyle $io, StatusEmailRunReport $report): void
    {
        $io->section('Customer e-mails');
        match ($report->stop) {
            StatusEmailStop::DryRun => $io->text(sprintf('Dry run: %d customer e-mail(s) due; nothing was sent.', $report->due)),
            StatusEmailStop::MailerDisabled => $io->text('The polkurier_shipment_status e-mail is disabled in sylius_mailer; nothing was sent.'),
            StatusEmailStop::AlreadyRunning => $io->text('Another run is sending customer e-mails; nothing to do.'),
            default => $io->definitionList(
                ['Due' => (string) $report->due],
                ['Sent' => (string) $report->sent],
                ['Failed' => (string) $report->failed],
                ['Skipped' => (string) $report->skipped],
                ['Lost to another run' => (string) $report->lost],
            ),
        };
        if (\in_array($report->stop, [StatusEmailStop::DryRun, StatusEmailStop::MailerDisabled, StatusEmailStop::AlreadyRunning], true)) {
            return;
        }
        $summary = sprintf('Customer e-mails %s: %s.', $report->correlationId, $report->stop->value);
        match ($report->stop) {
            StatusEmailStop::StoreFailure => $io->warning($summary . ' The e-mail log could not be read or written or the lock store is unavailable; see the "polkurier" log channel.'),
            StatusEmailStop::ConsecutiveFailures => $io->warning($summary . ' Sending failed repeatedly; check the mailer and the e-mail template.'),
            default => $io->text($summary),
        };
    }

    /** How long the rate-limit guard blocks the host now, read without changing it; empty when it does not block it. */
    private function guardNote(string $host): string
    {
        $state = $this->guard?->inspect($host);
        if (null === $state?->blockedUntil) {
            return '';
        }

        return sprintf(' The API guard blocks it until %s (%d rate-limit answer(s) in a row).', $state->blockedUntil->format('Y-m-d H:i:s'), $state->consecutiveRefusals);
    }

    /**
     * @throws \InvalidArgumentException when the option is not a whole number between 1 and $max
     */
    private static function intOption(InputInterface $input, string $name, int $max): ?int
    {
        $value = $input->getOption($name);
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || 1 !== preg_match('/^[1-9][0-9]{0,6}$/', $value) || (int) $value > $max) {
            throw new \InvalidArgumentException(sprintf('--%s must be a whole number from 1 to %d.', $name, $max));
        }

        return (int) $value;
    }

    /**
     * @throws \InvalidArgumentException when the option is not an environment name
     */
    private static function environmentOption(InputInterface $input): ?ApiEnvironment
    {
        $value = $input->getOption('environment');
        if (null === $value) {
            return null;
        }
        $environment = \is_string($value) ? ApiEnvironment::tryFrom($value) : null;
        if (null === $environment) {
            throw new \InvalidArgumentException('--environment must be "sandbox" or "production".');
        }

        return $environment;
    }
}
