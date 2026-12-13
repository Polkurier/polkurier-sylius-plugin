<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Console;

use Polkurier\SyliusPlugin\Application\Retention\PurgeRetainedData;
use Polkurier\SyliusPlugin\Application\Retention\RetentionReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console entry point of the data retention run (R10 S6, ADR-0019 D7, audit DB-01).
 *
 * Thin Sylius-side adapter: validates the options, runs PurgeRetainedData once and prints its counts. Meant for a
 * daily cron entry; without it nothing is ever purged. Anonymises the recipient data of Polkurier orders that reached
 * a final state, or that nobody has checked (created orders) or edited (drafts) for more than --days, and deletes the
 * read attempts (status checks, order checks, label downloads) older than that; the create and cancel attempts and
 * every open order stay (see RetentionStore). With --dry-run it only counts. The output holds counts, the period and
 * the cutoff date only. Exit code: 0 when the run ended, 1 when the database refused a step (the batches committed
 * before it stay), 2 for invalid options.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Anonymises old Polkurier recipient data and deletes old read attempts.')]
final class PurgeRetentionCommand extends Command
{
    public const NAME = 'polkurier:retention:purge';

    public function __construct(private readonly PurgeRetainedData $purge)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, sprintf('Retention period in days (%d-%d).', PurgeRetainedData::MIN_DAYS, PurgeRetainedData::MAX_DAYS), (string) PurgeRetainedData::DEFAULT_DAYS)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be anonymised and deleted; no write.')
            ->setHelp(<<<'HELP'
                Run it from cron, e.g. daily at night:

                  30 3 * * * php bin/console polkurier:retention:purge --no-interaction

                Clears the frozen request and the recipient override of orders delivered or returned, once their status
                checks have stopped, and the frozen request of orders cancelled in Polkurier (their override stays until
                the cancellation is acknowledged, as the order may be shipped again). Also clears all three of a created
                order that has not been checked for the period, even when the status cron is not running. A draft
                untouched for the period loses its overridden address (the draft itself stays). A cancelled order keeps
                no frozen request or override in its history row (cleared at cancellation; this also covers older rows).
                Deletes status, order-check and label attempts older than the period. Orders in progress or of unknown
                outcome and the create and cancel attempts are never touched.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $days = $input->getOption('days');
        if (!\is_string($days) || 1 !== preg_match('/^[1-9][0-9]{0,4}$/', $days) || (int) $days < PurgeRetainedData::MIN_DAYS || (int) $days > PurgeRetainedData::MAX_DAYS) {
            $io->error(sprintf('--days must be a whole number from %d to %d.', PurgeRetainedData::MIN_DAYS, PurgeRetainedData::MAX_DAYS));

            return Command::INVALID;
        }

        $report = ($this->purge)((int) $days, (bool) $input->getOption('dry-run'));
        $this->print($io, $report);

        return $report->failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function print(SymfonyStyle $io, RetentionReport $report): void
    {
        $io->definitionList(
            ['Retention period' => sprintf('%d days (before %s)', $report->days, $report->cutoff->format('Y-m-d H:i:s'))],
            [($report->dryRun ? 'Orders to anonymise' : 'Orders anonymised') => (string) $report->shipments],
            [($report->dryRun ? 'Read attempts to delete' : 'Read attempts deleted') => (string) $report->attempts],
        );

        if ($report->failed) {
            $io->error('The database refused a step; the counts cover the batches committed before it. See the "polkurier" log channel.');

            return;
        }
        $io->success($report->dryRun ? 'Dry run: nothing was written.' : 'Retention run finished.');
    }
}
