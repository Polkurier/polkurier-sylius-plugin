<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Console;

use Polkurier\SyliusPlugin\Application\Credentials\KeyFilePermissions;
use Polkurier\SyliusPlugin\Application\Credentials\KeyRotationOutcome;
use Polkurier\SyliusPlugin\Application\Credentials\KeyRotationReport;
use Polkurier\SyliusPlugin\Application\Credentials\RotateEncryptionKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console entry point of the encryption key rotation (R10 S7, ADR-0019 D8).
 *
 * Thin Sylius-side adapter over RotateEncryptionKey: validates the options, runs the rotation or the dry run and prints
 * counts and the next step only; never a token, ciphertext or key content. It does not edit the configuration or any
 * key file: after a successful rotation the operator points `polkurier_sylius.encryption.key_path` to the new file and
 * clears the cache. Exit code: 0 rotated or verified, 1 refused or failed (nothing changed), 2 invalid options.
 *
 * @internal
 */
#[AsCommand(name: self::NAME, description: 'Re-encrypts the stored Polkurier API tokens with a new encryption key file.')]
final class RotateEncryptionKeyCommand extends Command
{
    public const NAME = 'polkurier:encryption:rotate-key';

    public function __construct(private readonly RotateEncryptionKey $rotateEncryptionKey)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('new-key', null, InputOption::VALUE_REQUIRED, 'Path of the new key file, in the same Halite format as the current key (generate it in a separate file; sylius:payment:generate-key always writes the configured payment key path).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only check that every token decrypts with the current key and that the new key works; write nothing.')
            ->setHelp(<<<'HELP'
                Re-encrypts every stored API token from the key in polkurier_sylius.encryption.key_path to the key in --new-key, in one
                database transaction: either every token is re-encrypted or none is. The command does not change the configuration or
                any key file. Afterwards point polkurier_sylius.encryption.key_path to the new file and clear the cache; until then the
                application cannot read the tokens, so run it in a maintenance window and do not edit API accounts meanwhile.
                By default the plugin key is the Sylius payment encryption key: keep that file for Sylius and give the plugin its own.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $newKey = $input->getOption('new-key');
        if (!\is_string($newKey) || '' === trim($newKey)) {
            $io->error('--new-key is required.');

            return Command::INVALID;
        }
        $dryRun = (bool) $input->getOption('dry-run');

        $report = ($this->rotateEncryptionKey)($newKey, $dryRun);
        $this->print($io, $report);
        $this->warnAboutOpenKeyFile($io, $newKey);

        return $report->outcome->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
    }

    private function print(SymfonyStyle $io, KeyRotationReport $report): void
    {
        match ($report->outcome) {
            KeyRotationOutcome::SameKeyPath => $io->error('The new key path is the configured key path. Generate the new key in a different file; the command never overwrites a key file.'),
            KeyRotationOutcome::SameKey => $io->error('The new key file holds the current key. Generate a new key instead of copying the current one.'),
            KeyRotationOutcome::NewKeyUnusable => $io->error('The new key file does not exist, is not readable or is not a valid encryption key. Nothing was changed.'),
            KeyRotationOutcome::UnreadableTokens => $io->error(sprintf(
                '%d of %d stored token(s) cannot be decrypted with the current key. Nothing was changed. Run polkurier:diagnose to see which channels are affected and enter those tokens again first.',
                $report->unreadableCount,
                $report->tokenCount,
            )),
            KeyRotationOutcome::Failed => $io->error(sprintf(
                'The re-encryption failed (%s) and was rolled back; all %d stored token(s) are unchanged and still use the current key.',
                $report->failure ?? 'unknown error',
                $report->tokenCount,
            )),
            KeyRotationOutcome::Verified => $io->success(sprintf(
                'Dry run: %d stored token(s) decrypt with the current key and re-encrypt with the new key. Nothing was changed.',
                $report->tokenCount,
            )),
            KeyRotationOutcome::Rotated => $io->success(sprintf(
                '%d stored token(s) re-encrypted with the new key.',
                $report->rewrittenCount,
            )),
        };

        if (KeyRotationOutcome::Rotated === $report->outcome) {
            $io->warning('Now switch polkurier_sylius.encryption.key_path to the new key file, clear the cache and run bin/console polkurier:diagnose to confirm the key and the stored tokens. Until then the tokens cannot be read. Keep a backup of the new key file together with the database backups.');
        }
        if ($report->sharedWithPayments && \in_array($report->outcome, [KeyRotationOutcome::Rotated, KeyRotationOutcome::Verified], true)) {
            $io->note('The current key is also the Sylius payment encryption key. Only Polkurier tokens are re-encrypted: leave the current key file in place for Sylius and point only the plugin to the new file.');
        }
    }

    /**
     * Warns, without refusing, when group or others can read the new key file: they could decrypt a database dump.
     */
    private function warnAboutOpenKeyFile(SymfonyStyle $io, string $newKey): void
    {
        $mode = KeyFilePermissions::exposedMode($newKey);
        if (null !== $mode) {
            $io->warning(sprintf('The new key file is accessible to group or others (mode %04o). Restrict it to the application user, for example chmod 600.', $mode));
        }
    }
}
