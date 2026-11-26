<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Console;

use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Connection\ConnectionTestReport;
use Polkurier\SyliusPlugin\Application\Connection\ConnectionTestStep;
use Polkurier\SyliusPlugin\Application\Connection\TestConnection;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console entry point of the connection test (R9 S7, ADR-0018 D4); the CLI twin of the admin "test connection" action.
 *
 * Thin Sylius-side adapter over the same read-only TestConnection use case the admin action runs: validates the
 * options, runs the test of one channel and environment (default: the channel's active environment) and prints
 * the channel, environment, API host, the result of each step and whether the mock transport only simulated it.
 * The output never holds the login, token or account key. Nothing is stored here. Exit code: 0 when the test
 * succeeded, 1 when it failed, 2 for invalid options (missing or unknown channel, unknown environment, channel without
 * Polkurier settings).
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Tests the connection and credentials of a channel\'s Polkurier profile (read-only calls).')]
final class TestConnectionCommand extends Command
{
    public const NAME = 'polkurier:connection:test';

    /**
     * @param ChannelRepositoryInterface<\Sylius\Component\Core\Model\ChannelInterface> $channels
     */
    public function __construct(
        private readonly TestConnection $testConnection,
        private readonly ApiProfileProvider $profileProvider,
        private readonly ChannelRepositoryInterface $channels,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('channel', null, InputOption::VALUE_REQUIRED, 'Sylius channel code (required).')
            ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'sandbox or production; default: the channel\'s active environment.')
            ->setHelp('Runs "heartbeat" and then "test_auth_api" for the saved profile. Neither call creates or changes anything at Polkurier.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $channel = $input->getOption('channel');
        if (!\is_string($channel) || '' === $channel) {
            $io->error('--channel is required.');

            return Command::INVALID;
        }
        if (null === $this->channels->findOneByCode($channel)) {
            $io->error(sprintf('Channel "%s" does not exist.', $channel));

            return Command::INVALID;
        }

        $value = $input->getOption('environment');
        $environment = null;
        if (null !== $value) {
            $environment = \is_string($value) ? ApiEnvironment::tryFrom($value) : null;
            if (null === $environment) {
                $io->error('--environment must be "sandbox" or "production".');

                return Command::INVALID;
            }
        }

        try {
            $environment ??= $this->profileProvider->getActiveEnvironment($channel);
        } catch (ConfigurationException) {
            $io->error(sprintf('Channel "%s" has no Polkurier settings.', $channel));

            return Command::INVALID;
        }

        $report = ($this->testConnection)($channel, $environment);
        $this->print($io, $report);

        return $report->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }

    private function print(SymfonyStyle $io, ConnectionTestReport $report): void
    {
        $io->definitionList(
            ['Channel' => $report->channelCode],
            ['Environment' => $report->environment->value],
            ['Host' => $this->host($report)],
        );

        $failed = $report->failedStep;
        $rows = [];
        foreach (ConnectionTestStep::cases() as $step) {
            $rows[] = [$step->value, $this->stepResult($step, $failed, $report)];
        }
        $io->table(['Step', 'Result'], $rows);

        if ($report->isSuccessful()) {
            $io->success($report->simulated
                ? sprintf('Connection test passed (SIMULATED by the mock transport; no API was contacted). Correlation id: %s.', $report->correlationId)
                : sprintf('Connection test passed. Correlation id: %s.', $report->correlationId));

            return;
        }
        $io->error(sprintf(
            'Connection test failed at step "%s": %s. Correlation id: %s.',
            $failed?->value,
            $report->configurationProblem?->value ?? $report->errorCategory?->value ?? 'unknown',
            $report->correlationId,
        ));
    }

    /** Result of one step: steps after the failed one were never attempted. */
    private function stepResult(ConnectionTestStep $step, ?ConnectionTestStep $failed, ConnectionTestReport $report): string
    {
        $order = ConnectionTestStep::cases();
        if (null === $failed) {
            return $report->simulated ? 'ok (simulated)' : 'ok';
        }
        $position = array_search($step, $order, true);
        $failedPosition = array_search($failed, $order, true);

        return match (true) {
            $position < $failedPosition => 'ok',
            $position === $failedPosition => 'failed',
            default => 'not run',
        };
    }

    /** Host of the tested profile; "-" when the profile cannot be loaded (the report then names the problem). */
    private function host(ConnectionTestReport $report): string
    {
        try {
            return $this->profileProvider->getProfile($report->channelCode, $report->environment)->getHost();
        } catch (ConfigurationException) {
            return '-';
        }
    }
}
