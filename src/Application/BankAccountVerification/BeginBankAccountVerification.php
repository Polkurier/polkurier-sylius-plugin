<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Port\LocalBankAccountVerifications;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionAccountKey;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * First step of the payout account verification after a `create_order` refusal 35 (ADR-0021 W3): decides whether
 * the statement page may be shown and builds the session flow for it.
 *
 * Lives in the Application layer between the Sylius admin GET/POST action of the draft page and the
 * BankAccountVerification port. It only reads: the channel's active profile, the shipment's latest bank-account
 * signal (BankAccountVerificationStore), the statement (`get_system_info`), the account book (`get_bank_accounts`)
 * and the PIN requirement (`get_account_info`). It sends no code and writes nothing, so a page refresh is harmless.
 * The flow is bound to the Polkurier account and the canonical number (VerificationFlow::accountFingerprint) and to
 * the transport and account (ConfirmationTarget), so the next steps refuse a flow started for another account.
 * Logs (channel `polkurier`) carry ids, outcomes and error codes only, never the number or the statement text.
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id?: int, bank_account_id?: int}
 *
 * @internal
 */
final class BeginBankAccountVerification
{
    /**
     * @param bool                            $simulated     whether the transport is `mock`, so nothing reaches Polkurier
     * @param VerificationFeatureMemory|null $featureMemory remembers the flag read here, so admin pages can offer the
     *                                                      verification without calling the API (ADR-0022 D4)
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly BankAccountVerification $verification,
        private readonly BankAccountVerificationStore $store,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly ?VerificationFeatureMemory $featureMemory = null,
        private readonly ?LocalBankAccountVerifications $localVerifications = null,
    ) {
    }

    /**
     * Starts the verification of the subject's payout account, or explains why it cannot start.
     *
     * Never throws for API or configuration failures: they are reported with a sanitized failure. A failure of
     * the store's read propagates; nothing was called then.
     *
     * A flow still in the session for the same account, number and target is resumed instead of replaced, so a
     * second click keeps the open token and the SMS counters (VerificationFlow::resumedWith()).
     *
     * @param VerificationSubject   $subject     shipment whose latest create_order attempt was refused with code 35, or a
     *                                           local bank account (no refusal signal is required for it)
     * @param string                $channelCode channel of the order, whose active profile is used
     * @param PayoutAccount         $account     the draft's COD payout account
     * @param VerificationFlow|null $current     flow from the admin session, null when there is none
     *
     * @return VerificationStepReport Ready with a new flow, Resumed with the continued one, or another
     *                                BeginVerificationOutcome without a flow
     */
    public function __invoke(VerificationSubject $subject, string $channelCode, PayoutAccount $account, ?VerificationFlow $current = null): VerificationStepReport
    {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
        ];
        $log += $subject->isShipment() ? ['shipment_id' => $subject->id()] : ['bank_account_id' => $subject->id()];

        $environment = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
        } catch (PolkurierApiException $exception) {
            $log['environment'] = $environment?->value;

            return $this->report(BeginVerificationOutcome::Configuration, $log, $environment, null, AttemptFailure::fromException($exception));
        }
        $log['environment'] = $environment->value;
        $log['host'] = $profile->getHost();

        $accountKey = SubmissionAccountKey::of($profile);
        if ($subject->isShipment()) {
            $signal = $this->store->latestSignal($subject->id());
            if (BankAccountSignalKind::NotVerified !== $signal?->kind) {
                return $this->report(BeginVerificationOutcome::NoRefusal, $log, $environment);
            }
            // The refusal must come from the account the channel uses now; another account has its own registry.
            if (null === $signal->accountKey || !hash_equals($accountKey, $signal->accountKey)) {
                return $this->report(BeginVerificationOutcome::ProfileChanged, $log, $environment);
            }
        }

        try {
            $statement = $this->verification->statement($profile, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            $this->featureMemory?->markFailed($profile);

            return $this->report(BeginVerificationOutcome::Failed, $log, $environment, null, AttemptFailure::fromException($exception));
        }
        $this->featureMemory?->remember($profile, $statement->supported);
        if (!$statement->supported || null === $statement->text || null === $statement->version) {
            return $this->report(BeginVerificationOutcome::FeatureOff, $log, $environment);
        }

        try {
            $state = $this->verification->accountState($profile, $account, $log['correlation_id']);
            if ($state->verified) {
                $this->markVerified($subject, $channelCode, $account, $accountKey);

                return $this->report(BeginVerificationOutcome::AlreadyVerified, $log, $environment);
            }

            $pinRequired = $this->verification->pinRequired($profile, $account, $log['correlation_id']) ?? false;
        } catch (PolkurierApiException $exception) {
            return $this->report(BeginVerificationOutcome::Failed, $log, $environment, null, AttemptFailure::fromException($exception));
        }

        $now = $this->clock->now();
        $fingerprint = VerificationFlow::accountFingerprint($accountKey, WireFormat::polishBankAccount($account->number) ?? $account->number);
        $target = ConfirmationTarget::key($profile, $this->simulated);
        if (null !== $current && !$current->isExpired($now) && hash_equals($current->account, $fingerprint) && hash_equals($current->target, $target)) {
            $flow = $current->resumedWith($statement->text, $statement->version, $state->isInBook(), $pinRequired);

            return $this->report(BeginVerificationOutcome::Resumed, $log, $environment, $flow);
        }

        $flow = VerificationFlow::start($fingerprint, $target, $statement->text, $statement->version, $state->isInBook(), $pinRequired, $now);

        return $this->report(BeginVerificationOutcome::Ready, $log, $environment, $flow);
    }

    /**
     * Remembers locally that Polkurier already holds the account as verified (version unknown); informational only.
     */
    private function markVerified(VerificationSubject $subject, string $channelCode, PayoutAccount $account, string $accountKey): void
    {
        if (null === $this->localVerifications) {
            return;
        }

        try {
            if ($subject->isShipment()) {
                $this->localVerifications->markVerifiedByNumber($channelCode, $account->number, $accountKey, null);
            } else {
                $this->localVerifications->markVerified($subject->id(), $accountKey, null);
            }
        } catch (\Throwable $exception) {
            // The marker is informational: whatever the port does, the outcome stays as the API decided it.
            $this->logger->warning('Polkurier bank account verification marker could not be stored.', [
                'exception_class' => get_debug_type($exception),
                $subject->logKey() => $subject->id(),
            ]);
        }
    }

    /**
     * @param LogContext $log
     */
    private function report(
        BeginVerificationOutcome $outcome,
        array $log,
        ?ApiEnvironment $environment,
        ?VerificationFlow $flow = null,
        ?AttemptFailure $failure = null,
    ): VerificationStepReport {
        $context = $log + [
            'outcome' => $outcome->value,
            'category' => $failure?->category->value,
            'api_error_code' => $failure?->apiErrorCode,
            'api_status_code' => $failure?->apiStatusCode,
            'in_book' => $flow?->inBook,
            'pin_required' => $flow?->pinRequired,
            'simulated' => $this->simulated,
        ];
        match (true) {
            null !== $failure => $this->logger->warning('Polkurier bank account verification could not start.', $context),
            BeginVerificationOutcome::Ready === $outcome => $this->logger->info('Polkurier bank account verification started.', $context),
            BeginVerificationOutcome::Resumed === $outcome => $this->logger->info('Polkurier bank account verification resumed.', $context + ['registers' => $flow?->registers, 'resends' => $flow?->resends]),
            default => $this->logger->info('Polkurier bank account verification not started.', $context),
        };

        return new VerificationStepReport($outcome, $log['correlation_id'], $flow, $failure, $environment, $this->simulated);
    }
}
