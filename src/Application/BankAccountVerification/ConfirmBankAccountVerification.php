<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerificationStore;
use Polkurier\SyliusPlugin\Application\Port\LocalBankAccountVerifications;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Query\VerificationSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\VerificationBudgetDecision;
use Polkurier\SyliusPlugin\Application\Port\VerificationPinBudget;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionAccountKey;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Last step of the payout account verification (ADR-0021 W3): submits the accepted account holder statement with
 * the two-factor code (`save_bank_account`) and records the call for the operation log.
 *
 * Lives in the Application layer between the Sylius admin POST action of the code page and the
 * BankAccountVerification port. Local checks come first and call nothing: the flow (alive, same account, transport
 * and number), the accepted statement, the shape of the code, a live and not exhausted token and the shape of the PIN
 * and its presence when the account needs one. Wrong PINs are counted per flow (VerificationFlow::MAX_INVALID_PINS)
 * and, over the HTTP transport, every PIN sent is counted per Polkurier account across the installation and across
 * payout numbers (VerificationPinBudget, keyed by SubmissionAccountKey), because the API's PIN block locks bank
 * account editing of the whole Polkurier account. That budget fails closed: when it cannot be checked the PIN is not
 * sent (PinLimitUnavailable). Under the lock of SendVerificationCode, held per Polkurier account, a fresh
 * `get_bank_accounts` read then decides between "already verified" and the save, and whether the save carries the
 * book entry's id: a save without an id always adds a row to the Polkurier book (API answer B3), so the choice is
 * never made from the state seen at the start.
 * The save is sent once and never replayed; when it may have been applied, one control read decides between
 * Verified and Unknown. Every save of a shipment is recorded as exactly one `verify_bank_account` attempt row
 * (BankAccountVerificationStore); a save for a local bank account is only logged.
 * Logs (channel `polkurier`) carry ids, outcomes and error codes, and the statement
 * version of a verified account (owner decision, ADR-0021); never the code, the PIN, the token id or the number.
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id?: int, bank_account_id?: int, exception_class?: string, book_entry?: bool, statement_version?: int, control_read?: bool, shared_limit?: bool}
 *
 * @internal
 */
final class ConfirmBankAccountVerification
{
    /** Longest code accepted locally; anything longer is a typo or a paste of the whole SMS. */
    public const MAX_CODE_LENGTH = 16;

    /**
     * Longest PIN sent; the contract gives no PIN format, so only the length (and no whitespace) is checked. A longer
     * value is a paste of something else and would only cost one of the account's few PIN attempts.
     */
    public const MAX_PIN_LENGTH = 16;

    /**
     * How each refusal of `save_bank_account` ends the step (contract 1.18.0, ADR-0021 fact (i)).
     *
     * @var array<string, ConfirmVerificationOutcome>
     */
    private const REFUSALS = [
        'TWO_FACTOR_INVALID_CODE' => ConfirmVerificationOutcome::InvalidCode,
        'TWO_FACTOR_CODE_EXPIRED' => ConfirmVerificationOutcome::ChallengeExpired,
        'TWO_FACTOR_CODE_REQUIRED' => ConfirmVerificationOutcome::CodeMissing,
        'FORBIDDEN' => ConfirmVerificationOutcome::PinRequired,
        'PIN_VERIFICATION_BUSY' => ConfirmVerificationOutcome::Busy,
        'PIN_ATTEMPTS_EXCEEDED' => ConfirmVerificationOutcome::PinBlocked,
        'BANK_ACCOUNT_OWNERSHIP_STATEMENT_REQUIRED' => ConfirmVerificationOutcome::StatementRequired,
        'PARAMETER_INVALID' => ConfirmVerificationOutcome::Rejected,
    ];

    /**
     * @param bool                       $simulated whether the transport is `mock`, so nothing reaches Polkurier
     * @param VerificationPinBudget|null $pinBudget installation-wide PIN attempts per Polkurier account; null for no
     *                                              shared limit (mock transport)
     * @param LocalBankAccountVerifications|null $localVerifications writes the informational "verified" marker of the local
     *                                                               account (ADR-0022 step 6); null for no marker
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly BankAccountVerification $verification,
        private readonly BankAccountVerificationStore $store,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly ?VerificationPinBudget $pinBudget = null,
        private readonly ?LocalBankAccountVerifications $localVerifications = null,
    ) {
    }

    /**
     * Verifies the payout account with the typed code, or explains why it did not.
     *
     * Never throws: API, configuration and recording failures are reported (a recording failure only in the log,
     * the admin's outcome stays as the API decided it).
     *
     * @param VerificationSubject   $subject     shipment (its attempt row is written) or local bank account (only logged)
     * @param VerificationFlow|null $flow        flow from the admin session, null when there is none
     * @param string                $channelCode channel of the order, whose active profile is used
     * @param PayoutAccount         $account     the draft's COD payout account, read again for this request
     * @param string                $code        two-factor code typed by the admin; surrounding spaces are ignored
     * @param string|null           $pin         bank account PIN typed by the admin, if any
     * @param int|null              $adminUserId admin who submitted the statement, recorded with the attempt
     *
     * @return VerificationStepReport a ConfirmVerificationOutcome and the flow to keep (null clears it)
     */
    public function __invoke(
        VerificationSubject $subject,
        ?VerificationFlow $flow,
        string $channelCode,
        PayoutAccount $account,
        #[\SensitiveParameter]
        string $code,
        #[\SensitiveParameter]
        ?string $pin,
        ?int $adminUserId,
    ): VerificationStepReport {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
        ];
        $log += $subject->isShipment() ? ['shipment_id' => $subject->id()] : ['bank_account_id' => $subject->id()];

        $now = $this->clock->now();
        if (null === $flow || $flow->isExpired($now)) {
            return $this->report(ConfirmVerificationOutcome::FlowInvalid, $log, null, null);
        }

        $environment = null;

        try {
            $environment = $this->profileProvider->getActiveEnvironment($channelCode);
            $profile = $this->profileProvider->getProfile($channelCode, $environment);
        } catch (PolkurierApiException $exception) {
            $log['environment'] = $environment?->value;

            return $this->report(ConfirmVerificationOutcome::Failed, $log, $environment, $flow, AttemptFailure::fromException($exception));
        }
        $log['environment'] = $environment->value;
        $log['host'] = $profile->getHost();

        $accountKey = SubmissionAccountKey::of($profile);
        if (!$this->matches($flow, $accountKey, $profile, $account)) {
            return $this->report(ConfirmVerificationOutcome::FlowInvalid, $log, $environment, null);
        }
        if ($flow->arePinAttemptsUsedUp()) {
            return $this->report(ConfirmVerificationOutcome::PinAttemptsUsedUp, $log, $environment, null);
        }
        if (!$flow->accepted) {
            return $this->report(ConfirmVerificationOutcome::StatementRequired, $log, $environment, $flow);
        }

        $code = trim($code);
        if ('' === $code || 1 === preg_match('/\s/u', $code) || mb_strlen($code) > self::MAX_CODE_LENGTH) {
            return $this->report(ConfirmVerificationOutcome::CodeMissing, $log, $environment, $flow);
        }
        if (!$flow->hasLiveChallenge($now) || null === $flow->challengeId || $flow->isChallengeExhausted()) {
            return $this->report(ConfirmVerificationOutcome::ChallengeExpired, $log, $environment, $flow->withoutChallenge());
        }

        $pin = null === $pin || '' === trim($pin) ? null : trim($pin);
        // A malformed PIN would only cost one of the account's PIN attempts: refused here, nothing is sent.
        if (null !== $pin && (1 === preg_match('/\s/u', $pin) || mb_strlen($pin) > self::MAX_PIN_LENGTH)) {
            return $this->report(ConfirmVerificationOutcome::PinRequired, $log, $environment, $flow);
        }
        if ($flow->pinRequired && null === $pin) {
            return $this->report(ConfirmVerificationOutcome::PinRequired, $log, $environment, $flow);
        }

        // Per Polkurier account, like the API's PIN check: two numbers of one account never save at the same time.
        $lock = $this->lockFactory->createLock(SendVerificationCode::LOCK_PREFIX . $accountKey, SendVerificationCode::LOCK_TTL_SECONDS, autoRelease: false);
        if (!$lock->acquire(false)) {
            return $this->report(ConfirmVerificationOutcome::Busy, $log, $environment, $flow);
        }

        try {
            return $this->confirm(new ConfirmStep($subject, $flow, $profile, $accountKey, $environment, $account, $adminUserId), $flow->challengeId, $code, $pin, $log, $lock);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id']);
        }
    }

    /**
     * Reads the book again, then sends the save exactly once and settles its outcome.
     *
     * @param LogContext $log
     */
    private function confirm(
        ConfirmStep $step,
        #[\SensitiveParameter]
        string $challengeId,
        #[\SensitiveParameter]
        string $code,
        #[\SensitiveParameter]
        ?string $pin,
        array $log,
        SharedLockInterface $lock,
    ): VerificationStepReport {
        $subject = $step->subject;
        $flow = $step->flow;
        $profile = $step->profile;
        $accountKey = $step->accountKey;
        $environment = $step->environment;
        $account = $step->account;

        try {
            $state = $this->verification->accountState($profile, $account, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            return $this->report(ConfirmVerificationOutcome::Failed, $log, $environment, $flow, AttemptFailure::fromException($exception));
        }
        if ($state->verified) {
            $this->markVerified($subject, $profile, $account, null, $log);

            return $this->report(ConfirmVerificationOutcome::AlreadyVerified, $log, $environment, null);
        }

        // The read may have taken a while; the save needs the lock's full TTL.
        try {
            $lock->refresh();
        } catch (LockException) {
            return $this->report(ConfirmVerificationOutcome::Busy, $log, $environment, $flow);
        }

        // Only a PIN that is really sent counts: the API ignores an empty one, and the read above may end the step.
        if (null !== $pin && null !== $this->pinBudget) {
            try {
                $decision = $this->pinBudget->tryConsume($accountKey);
            } catch (\Throwable $exception) {
                // A custom budget that throws is a budget that could not be checked. Class only, never the message.
                $log['exception_class'] = get_debug_type($exception);
                $decision = VerificationBudgetDecision::Unavailable;
            }
            // Fail closed: a PIN the plugin cannot count may lock bank account editing of the whole account.
            if (VerificationBudgetDecision::Exhausted === $decision) {
                return $this->report(ConfirmVerificationOutcome::PinLimitReached, $log + ['shared_limit' => true], $environment, null);
            }
            if (VerificationBudgetDecision::Unavailable === $decision) {
                return $this->report(ConfirmVerificationOutcome::PinLimitUnavailable, $log, $environment, $flow);
            }
        }

        $startedAt = $this->clock->now();
        $submission = new VerificationSubmission($account, $state->entry, $challengeId, $code, $pin);
        $log += ['book_entry' => $state->isInBook()];

        try {
            $this->verification->verify($profile, $submission, $log['correlation_id']);
        } catch (PolkurierApiException $exception) {
            $failure = AttemptFailure::fromException($exception);
            if ($failure->mayHaveBeenApplied) {
                return $this->uncertain($step, $failure, $startedAt, $log, $lock);
            }
            if (!$failure->requestSent) {
                return $this->settle($step, ConfirmVerificationOutcome::Failed, AttemptResult::NotSent, $flow, $failure, $startedAt, $log);
            }

            [$outcome, $next] = $this->refusal($flow, $failure->apiErrorCode, null !== $pin);

            return $this->settle($step, $outcome, AttemptResult::Rejected, $next, $failure, $startedAt, $log);
        } catch (\Throwable $exception) {
            // Whatever broke after the request may have left counts as uncertain. Class only: the message may quote data.
            $log['exception_class'] = get_debug_type($exception);
            $failure = new AttemptFailure(ApiErrorCategory::Unknown, requestSent: true, mayHaveBeenApplied: true);

            return $this->uncertain($step, $failure, $startedAt, $log, $lock);
        }

        $this->markVerified($subject, $profile, $account, $flow->statementVersion, $log);

        return $this->settle($step, ConfirmVerificationOutcome::Verified, AttemptResult::Verified, null, null, $startedAt, $log + ['statement_version' => $flow->statementVersion]);
    }

    /**
     * Outcome and next flow of a save the API refused before storing anything.
     *
     * @param bool $pinSent whether the save carried a PIN, so FORBIDDEN means a wrong PIN rather than a missing one
     *
     * @return array{ConfirmVerificationOutcome, VerificationFlow|null}
     */
    private function refusal(VerificationFlow $flow, ?string $apiErrorCode, bool $pinSent): array
    {
        $outcome = null === $apiErrorCode ? null : (self::REFUSALS[$apiErrorCode] ?? null);

        return match ($outcome) {
            ConfirmVerificationOutcome::InvalidCode => $flow->withInvalidCode()->isChallengeExhausted()
                ? [ConfirmVerificationOutcome::ChallengeExpired, $flow->withoutChallenge()]
                : [ConfirmVerificationOutcome::InvalidCode, $flow->withInvalidCode()],
            ConfirmVerificationOutcome::ChallengeExpired => [$outcome, $flow->withoutChallenge()],
            // A wrong or missing PIN does not use up the code (fact (i)): the admin types the PIN and sends again. Only
            // a PIN that was sent counts, and the flow ends at its limit before the API blocks the whole account.
            ConfirmVerificationOutcome::PinRequired => match (true) {
                !$pinSent => [$outcome, $flow->withPinRequired()],
                $flow->withInvalidPin()->arePinAttemptsUsedUp() => [ConfirmVerificationOutcome::PinAttemptsUsedUp, null],
                default => [$outcome, $flow->withPinRequired()->withInvalidPin()],
            },
            ConfirmVerificationOutcome::StatementRequired => [$outcome, $flow->withoutAcceptance()],
            ConfirmVerificationOutcome::PinBlocked, ConfirmVerificationOutcome::Rejected => [$outcome, null],
            ConfirmVerificationOutcome::CodeMissing, ConfirmVerificationOutcome::Busy => [$outcome, $flow],
            // A refusal the contract does not name: nothing was stored, the admin may try again.
            default => [ConfirmVerificationOutcome::Failed, $flow],
        };
    }

    /**
     * The save may have been applied: one control read, never a second save.
     *
     * @param LogContext $log
     */
    private function uncertain(
        ConfirmStep $step,
        AttemptFailure $failure,
        \DateTimeImmutable $startedAt,
        array $log,
        SharedLockInterface $lock,
    ): VerificationStepReport {
        $subject = $step->subject;
        $flow = $step->flow;
        $profile = $step->profile;
        $account = $step->account;

        try {
            $lock->refresh();
        } catch (LockException) {
            // The control read changes nothing, so it runs even when the lock could not be extended.
        }

        try {
            $verified = $this->verification->accountState($profile, $account, $log['correlation_id'])->verified;
        } catch (PolkurierApiException) {
            $verified = false;
        }

        if ($verified) {
            $this->markVerified($subject, $profile, $account, $flow->statementVersion, $log);

            return $this->settle($step, ConfirmVerificationOutcome::Verified, AttemptResult::Verified, null, null, $startedAt, $log + ['statement_version' => $flow->statementVersion, 'control_read' => true]);
        }

        return $this->settle($step, ConfirmVerificationOutcome::Unknown, AttemptResult::Unknown, null, $failure, $startedAt, $log + ['control_read' => true]);
    }

    /**
     * Records the one attempt row of the save and reports its outcome.
     *
     * @param LogContext $log
     */
    private function settle(
        ConfirmStep $step,
        ConfirmVerificationOutcome $outcome,
        AttemptResult $result,
        ?VerificationFlow $flow,
        ?AttemptFailure $failure,
        \DateTimeImmutable $startedAt,
        array $log,
    ): VerificationStepReport {
        $subject = $step->subject;
        $profile = $step->profile;
        $environment = $step->environment;
        $adminUserId = $step->adminUserId;

        if (!$subject->isShipment()) {
            // A bank account has no create_order row to hang the attempt on; its outcome is in the log (report()).
            return $this->report($outcome, $log, $environment, $flow, $failure, $result);
        }

        try {
            $this->store->record($subject->id(), new BankAccountVerificationAttempt(
                $result,
                $environment,
                $profile->getHost(),
                SubmissionAccountKey::of($profile),
                $log['correlation_id'],
                $failure,
                $this->simulated,
                $adminUserId,
                $startedAt,
                $this->clock->now(),
            ));
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier bank account verification attempt could not be recorded.', [
                'channel' => $log['channel'],
                'outcome' => $outcome->value,
                'exception_class' => get_debug_type($exception),
                'correlation_id' => $log['correlation_id'],
                $subject->logKey() => $subject->id(),
            ]);
        }

        return $this->report($outcome, $log, $environment, $flow, $failure, $result);
    }

    /**
     * Remembers locally that Polkurier confirmed the account: the subject's own bank account, or the channel's accounts
     * with the draft's number. Informational only; the port swallows its own failures.
     *
     * @param LogContext $log
     */
    private function markVerified(VerificationSubject $subject, ApiProfile $profile, PayoutAccount $account, ?int $statementVersion, array $log): void
    {
        if (null === $this->localVerifications) {
            return;
        }

        $accountKey = SubmissionAccountKey::of($profile);

        try {
            if ($subject->isShipment()) {
                $this->localVerifications->markVerifiedByNumber($log['channel'], $account->number, $accountKey, $statementVersion);
            } else {
                $this->localVerifications->markVerified($subject->id(), $accountKey, $statementVersion);
            }
        } catch (\Throwable $exception) {
            // The marker is informational: whatever the port does, the verification stays as the API decided it.
            $this->logger->warning('Polkurier bank account verification marker could not be stored.', [
                'exception_class' => get_debug_type($exception),
                $subject->logKey() => $subject->id(),
                'correlation_id' => $log['correlation_id'],
            ]);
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
     * @param LogContext $log
     */
    private function report(
        ConfirmVerificationOutcome $outcome,
        array $log,
        ?ApiEnvironment $environment,
        ?VerificationFlow $flow,
        ?AttemptFailure $failure = null,
        ?AttemptResult $result = null,
    ): VerificationStepReport {
        $context = $log + [
            'outcome' => $outcome->value,
            'result' => $result?->value,
            'category' => $failure?->category->value,
            'api_error_code' => $failure?->apiErrorCode,
            'api_status_code' => $failure?->apiStatusCode,
            'simulated' => $this->simulated,
        ];
        match ($outcome) {
            ConfirmVerificationOutcome::Verified => $this->logger->info('Polkurier bank account verified.', $context),
            ConfirmVerificationOutcome::Unknown, ConfirmVerificationOutcome::Failed, ConfirmVerificationOutcome::PinLimitUnavailable => $this->logger->warning('Polkurier bank account verification failed.', $context),
            default => $this->logger->info('Polkurier bank account not verified.', $context),
        };

        return new VerificationStepReport($outcome, $log['correlation_id'], $flow, $failure, $environment, $this->simulated);
    }
}
