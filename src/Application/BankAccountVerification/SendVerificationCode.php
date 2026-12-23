<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\DefinitiveRefusalException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\VerificationBudgetDecision;
use Polkurier\SyliusPlugin\Application\Port\TwoFactorChallenges;
use Polkurier\SyliusPlugin\Application\Port\VerificationCodeBudget;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionAccountKey;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Second step of the payout account verification (ADR-0021 W3): sends the two-factor code once the admin accepted
 * the account holder statement, or sends the open token's code again.
 *
 * Lives in the Application layer between the Sylius admin POST action of the statement/code page and the
 * TwoFactorChallenges port. Every register() sends a real SMS and opens a token, so it runs only on an explicit
 * click, never while a token is live (a repeated POST shows the code page again instead) and at most
 * VerificationFlow::MAX_REGISTERS times per flow; resends follow the flow's interval and limit. Over the HTTP
 * transport every register or resend also takes one code from the installation-wide VerificationCodeBudget of the
 * Polkurier account (SubmissionAccountKey, shared by every payout number of the account), so other sessions and other
 * numbers cannot add up to more SMS than the API tolerates; when the budget cannot be checked the code is still sent
 * (fail open, the per-flow limits apply). The flow must still match the channel's active account, transport and the
 * draft's number, and a non-blocking lock per Polkurier account keeps two tabs or two numbers of one account from
 * sending at once (ConfirmBankAccountVerification takes the same lock). Nothing is recorded in
 * the database: the audit row belongs to the `save_bank_account` call. Logs (channel `polkurier`) carry ids,
 * outcomes and error codes, never the token id, the number or the statement.
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, exception_class?: string, shared_limit?: bool}
 *
 * @internal
 */
final class SendVerificationCode
{
    /**
     * Prefix of the lock shared with ConfirmBankAccountVerification; the SubmissionAccountKey of the Polkurier account
     * (64 hex characters) follows, so the lock covers every payout number of the account.
     */
    public const LOCK_PREFIX = 'polkurier_bank_verification_';

    /**
     * Longer than one guarded API call (the largest `timeouts.total` plus the guard's lock waits), so a slow call
     * cannot outlive the lock; ConfirmBankAccountVerification refreshes it between its calls. The lock is released as
     * soon as the step ends.
     */
    public const LOCK_TTL_SECONDS = 70.0;

    /**
     * @param bool                        $simulated  whether the transport is `mock`, so nothing reaches Polkurier
     * @param VerificationCodeBudget|null $codeBudget installation-wide code budget per Polkurier account; null for no
     *                                                shared limit (mock transport)
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly TwoFactorChallenges $challenges,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly ?VerificationCodeBudget $codeBudget = null,
    ) {
    }

    /**
     * Sends (or sends again) the two-factor code of the flow, or explains why it did not.
     *
     * Never throws for API or configuration failures: they are reported with a sanitized failure and the flow is
     * kept, so the admin may try again.
     *
     * @param VerificationFlow|null $flow              flow from the admin session, null when there is none
     * @param string                $channelCode       channel of the order, whose active profile is used
     * @param PayoutAccount         $account           the draft's COD payout account, read again for this request
     * @param bool                  $statementAccepted whether the admin ticked the statement in this request
     * @param bool                  $resend            whether the admin asked to send the open token's code again
     *
     * @return VerificationStepReport a SendCodeOutcome and the flow to keep (null clears it)
     */
    public function __invoke(?VerificationFlow $flow, string $channelCode, PayoutAccount $account, bool $statementAccepted, bool $resend): VerificationStepReport
    {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
        ];

        $now = $this->clock->now();
        if (null === $flow || $flow->isExpired($now)) {
            return $this->report(SendCodeOutcome::FlowInvalid, $log, null, null);
        }

        $environment = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
        } catch (PolkurierApiException $exception) {
            $log['environment'] = $environment?->value;

            return $this->report(SendCodeOutcome::Failed, $log, $environment, $flow, AttemptFailure::fromException($exception));
        }
        $log['environment'] = $environment->value;
        $log['host'] = $profile->getHost();

        $accountKey = SubmissionAccountKey::of($profile);
        if (!$this->matches($flow, $accountKey, $profile, $account)) {
            return $this->report(SendCodeOutcome::FlowInvalid, $log, $environment, null);
        }
        if (!$statementAccepted && !$flow->accepted) {
            return $this->report(SendCodeOutcome::NotAccepted, $log, $environment, $flow);
        }

        $lock = $this->lockFactory->createLock(self::LOCK_PREFIX . $accountKey, self::LOCK_TTL_SECONDS, autoRelease: false);
        if (!$lock->acquire(false)) {
            // The flow as loaded: a step that did nothing must not overwrite what the other request stores.
            return $this->report(SendCodeOutcome::Busy, $log, $environment, $flow);
        }
        if ($statementAccepted) {
            $flow = $flow->withAccepted();
        }

        try {
            return $resend
                ? $this->resend($flow, $profile, $accountKey, $environment, $account, $log)
                : $this->register($flow, $profile, $accountKey, $environment, $account, $log);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id']);
        }
    }

    /**
     * @param LogContext $log
     */
    private function register(VerificationFlow $flow, ApiProfile $profile, string $accountKey, ApiEnvironment $environment, PayoutAccount $account, array $log): VerificationStepReport
    {
        $now = $this->clock->now();
        // A live token means the code is on its way already: a repeated POST must not send another SMS.
        if ($flow->hasLiveChallenge($now)) {
            return $this->report(SendCodeOutcome::AlreadySent, $log, $environment, $flow);
        }
        if (!$flow->canRegister($now)) {
            return $this->report(SendCodeOutcome::LimitReached, $log, $environment, $flow);
        }
        if (!$this->consumeSharedBudget($accountKey, $log)) {
            return $this->report(SendCodeOutcome::LimitReached, $log + ['shared_limit' => true], $environment, $flow);
        }

        try {
            $challenge = $this->challenges->register($profile, $account, $log['correlation_id']);
        } catch (\Throwable $exception) {
            return $this->failed($exception, $log, $environment, $flow, $flow->withRegisterAttempt());
        }

        return $this->report(SendCodeOutcome::Sent, $log, $environment, $flow->withChallenge($challenge, $this->clock->now()));
    }

    /**
     * @param LogContext $log
     */
    private function resend(VerificationFlow $flow, ApiProfile $profile, string $accountKey, ApiEnvironment $environment, PayoutAccount $account, array $log): VerificationStepReport
    {
        $now = $this->clock->now();
        if (!$flow->hasLiveChallenge($now) || null === $flow->challengeId) {
            return $this->report(SendCodeOutcome::FlowInvalid, $log, $environment, $flow->withoutChallenge());
        }
        if (!$flow->canResend($now)) {
            $outcome = $flow->resends >= VerificationFlow::MAX_RESENDS ? SendCodeOutcome::LimitReached : SendCodeOutcome::TooSoon;

            return $this->report($outcome, $log, $environment, $flow);
        }
        if (!$this->consumeSharedBudget($accountKey, $log)) {
            return $this->report(SendCodeOutcome::LimitReached, $log + ['shared_limit' => true], $environment, $flow);
        }

        try {
            $challenge = $this->challenges->resend($profile, $account, $flow->challengeId, $log['correlation_id']);
        } catch (\Throwable $exception) {
            return $this->failed($exception, $log, $environment, $flow, $flow->withResendAttempt($this->clock->now()));
        }

        return $this->report(SendCodeOutcome::Resent, $log, $environment, $flow->withResent($challenge, $this->clock->now()));
    }

    /**
     * One code from the installation-wide budget of the Polkurier account. Fails open: only an exhausted budget stops
     * the code; one that cannot be checked (or throws) lets it go, the per-flow limits still apply.
     *
     * @param LogContext $log
     */
    private function consumeSharedBudget(string $accountKey, array $log): bool
    {
        if (null === $this->codeBudget) {
            return true;
        }

        try {
            return VerificationBudgetDecision::Exhausted !== $this->codeBudget->tryConsume($accountKey);
        } catch (\Throwable $exception) {
            // Class only: the message of a custom implementation may quote its key.
            $this->logger->warning('Could not check the bank account verification code budget; the code is sent anyway.', [
                'channel' => $log['channel'],
                'correlation_id' => $log['correlation_id'],
                'exception_class' => get_debug_type($exception),
            ]);

            return true;
        }
    }

    /**
     * The flow belongs to the channel's current account and transport and to the number the draft holds now.
     */
    private function matches(VerificationFlow $flow, string $accountKey, ApiProfile $profile, PayoutAccount $account): bool
    {
        $fingerprint = VerificationFlow::accountFingerprint(
            $accountKey,
            WireFormat::polishBankAccount($account->number) ?? $account->number,
        );

        return hash_equals($fingerprint, $flow->account) && hash_equals(ConfirmationTarget::key($profile, $this->simulated), $flow->target);
    }

    /**
     * Reports a register or resend that threw. A call that left the plugin counts against the flow's limits (the API
     * may have sent an SMS), so failures cannot be retried without bound; one stopped before sending (configuration,
     * the host guard) counts nothing.
     *
     * @param LogContext       $log
     * @param VerificationFlow $flow    flow before the call
     * @param VerificationFlow $counted the same flow with the attempt counted
     */
    private function failed(\Throwable $exception, array $log, ApiEnvironment $environment, VerificationFlow $flow, VerificationFlow $counted): VerificationStepReport
    {
        if ($exception instanceof DefinitiveRefusalException) {
            return $this->report(SendCodeOutcome::Refused, $log, $environment, $counted, AttemptFailure::fromException($exception));
        }
        if ($exception instanceof PolkurierApiException) {
            $failure = AttemptFailure::fromException($exception);

            return $this->report(SendCodeOutcome::Failed, $log, $environment, $failure->requestSent ? $counted : $flow, $failure);
        }

        // Not a categorized API failure, raised after the call started: counted as sent. Class only, its message may
        // quote request data.
        $log['exception_class'] = get_debug_type($exception);

        return $this->report(SendCodeOutcome::Failed, $log, $environment, $counted, new AttemptFailure(ApiErrorCategory::Unknown, requestSent: true));
    }

    /**
     * @param LogContext $log
     */
    private function report(
        SendCodeOutcome $outcome,
        array $log,
        ?ApiEnvironment $environment,
        ?VerificationFlow $flow,
        ?AttemptFailure $failure = null,
    ): VerificationStepReport {
        $context = $log + [
            'outcome' => $outcome->value,
            'category' => $failure?->category->value,
            'api_error_code' => $failure?->apiErrorCode,
            'api_status_code' => $failure?->apiStatusCode,
            'registers' => $flow?->registers,
            'resends' => $flow?->resends,
            'simulated' => $this->simulated,
        ];
        match (true) {
            null !== $failure => $this->logger->warning('Polkurier bank account verification code not sent.', $context),
            SendCodeOutcome::Sent === $outcome, SendCodeOutcome::Resent === $outcome => $this->logger->info('Polkurier bank account verification code sent.', $context),
            default => $this->logger->info('Polkurier bank account verification code not sent.', $context),
        };

        return new VerificationStepReport($outcome, $log['correlation_id'], $flow, $failure, $environment, $this->simulated);
    }
}
