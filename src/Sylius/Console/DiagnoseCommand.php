<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Console;

use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\RunDiagnostics;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console entry point of the offline configuration check of the plugin (R9 S6, ADR-0018 D7).
 *
 * Thin Sylius-side adapter: runs RunDiagnostics once and prints one table row per check (id, status, message).
 * Makes no API call and no write, and prints no secret: no token, login, encryption key or account key; hosts, channel
 * codes, key file path and adapter class names only. With --require-shared-stores (several application servers) a
 * server-local lock or cache store is an error and an unrecognised one a warning. Exit code: 0 when no check ended
 * with an error (warnings are fine), 1 when at least one did; with --fail-on-warning a warning also gives 1
 * (an unknown result never does).
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Checks the Polkurier plugin configuration offline (no API call, no write).')]
final class DiagnoseCommand extends Command
{
    public const NAME = 'polkurier:diagnose';

    public function __construct(private readonly RunDiagnostics $diagnostics)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('require-shared-stores', null, InputOption::VALUE_NONE, 'For deployments with several application servers: a local lock or cache store is an error, an unrecognised one a warning.')
            ->addOption('fail-on-warning', null, InputOption::VALUE_NONE, 'Exit with 1 also when a check ended with a warning (an unknown result does not count).')
            ->setHelp(<<<'HELP'
                Checks transport and URL policy, the encryption key, each channel's settings, the status sync cron,
                shipments and customer e-mails that wait too long for it, and whether the lock and cache stores are
                shared between servers. Nothing is sent and nothing is written.

                  php bin/console polkurier:diagnose --require-shared-stores

                Exit code: 0 without errors, 1 with at least one error; --fail-on-warning makes a warning exit with 1 too.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $report = ($this->diagnostics)((bool) $input->getOption('require-shared-stores'));

        $io->table(['Check', 'Status', 'Message'], array_map(
            static fn ($result): array => [$result->id, strtoupper($result->status->value), $result->message],
            $report->results,
        ));

        $summary = sprintf(
            '%d error(s), %d warning(s), %d unknown.',
            $report->count(CheckStatus::Error),
            $report->count(CheckStatus::Warning),
            $report->count(CheckStatus::Unknown),
        );
        if ($report->hasErrors()) {
            $io->error($summary);

            return Command::FAILURE;
        }
        if ((bool) $input->getOption('fail-on-warning') && $report->count(CheckStatus::Warning) > 0) {
            $io->warning($summary);

            return Command::FAILURE;
        }
        $io->success($summary);

        return Command::SUCCESS;
    }
}
