<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\BeginVerificationOutcome;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\ConfirmVerificationOutcome;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\SendCodeOutcome;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationStepReport;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationSubjectKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the flash message of each step of the payout account verification (ADR-0021 W3) and of the refusals the
 * verification actions make themselves before any step runs.
 *
 * Follows CreateShipmentPresenter: the outcome decides the flash type and the message, a generic failure message
 * (could not start, send or confirm; an uncertain save) adds the error category of the failed call while a specific
 * one (wrong code, PIN required, refused) does not repeat it, the mock transport adds a "simulated" note and every
 * message ends with the correlation id that leads to the log entries. Only outcome codes are used: the API's own `response` texts never reach the admin
 * (they can carry personal data). A verified account only says the order can be created again; the order is never
 * created automatically (ADR-0021 D6). A verification started from a local bank account (ADR-0022) uses the
 * `_bank_account` variant of the messages that mention the draft or the order.
 *
 * @internal
 */
final class BankAccountVerificationPresenter
{
    /** The shipment can no longer be edited (Sylius states), so its account is not verified from here. */
    public const REFUSED_NOT_EDITABLE = 'not_editable';

    /** The draft has no cash on delivery returned to a labelled bank account. */
    public const REFUSED_MISSING_ACCOUNT = 'missing_account';

    /** No verification is in progress for the shipment, or it expired. */
    public const REFUSED_FLOW_MISSING = 'flow_missing';

    /** The channel's Polkurier account or transport changed since the verification started. */
    public const REFUSED_ACCOUNT_CHANGED = 'account_changed';

    /**
     * Writes to Polkurier are switched off in this installation (`order_submission.enabled: false`), so the
     * verification, which sends SMS and saves the account book, is refused like order creation.
     */
    public const REFUSED_SUBMISSION_DISABLED = 'submission_disabled';

    private const DOMAIN = 'flashes';

    private const KEY = 'polkurier_sylius.bank_verification.';

    /**
     * Messages that talk about the shipment draft or the order ("create the order again", "start from the draft") and
     * have a sibling `<key>_bank_account` for the verification started from a local bank account (ADR-0022).
     */
    private const BANK_ACCOUNT_VARIANTS = [
        'begin.already_verified',
        'begin.feature_off',
        'send.flow_invalid',
        'confirm.verified',
        'confirm.already_verified',
        'confirm.flow_invalid',
        'refused.flow_missing',
        'refused.missing_account',
    ];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Message and flash type for the outcome of one verification step.
     *
     * @param VerificationStepReport $report what Begin, Send or Confirm ended with
     * @param VerificationSubjectKind $kind  what the verification runs for; a bank account gets its own wording where
     *                                       the shipment text speaks of the draft or the order
     */
    public function present(VerificationStepReport $report, VerificationSubjectKind $kind = VerificationSubjectKind::Shipment): ActionResult
    {
        $parameters = ['%id%' => $report->correlationId];
        $outcome = $report->outcome;
        [$type, $key, $showsCategory] = match (true) {
            $outcome instanceof BeginVerificationOutcome => [self::beginType($outcome), 'begin.' . $outcome->value, self::beginShowsCategory($outcome)],
            $outcome instanceof SendCodeOutcome => [self::sendType($outcome), 'send.' . $outcome->value, self::sendShowsCategory($outcome)],
            default => [self::confirmType($outcome), 'confirm.' . $outcome->value, self::confirmShowsCategory($outcome)],
        };

        $message = $this->translator->trans(self::KEY . self::variant($key, $kind), $parameters, self::DOMAIN);
        // Only a generic message needs the category; a specific one already says what happened.
        if (null !== $report->failure && $showsCategory) {
            $message .= ' ' . $this->translator->trans($report->failure->category->translationKey());
        }
        if ($report->simulated) {
            $message .= ' ' . $this->translator->trans(self::KEY . 'simulated', $parameters, self::DOMAIN);
        }

        return new ActionResult($type, $message . ' ' . $this->translator->trans(self::KEY . 'correlation', $parameters, self::DOMAIN));
    }

    /**
     * Error message of a refusal made by a verification action before any step runs; no API was called.
     *
     * @param self::REFUSED_*         $reason why the action refused
     * @param VerificationSubjectKind $kind   what the verification runs for
     */
    public function refusal(string $reason, VerificationSubjectKind $kind = VerificationSubjectKind::Shipment): ActionResult
    {
        return new ActionResult('error', $this->translator->trans(self::KEY . self::variant('refused.' . $reason, $kind), [], self::DOMAIN));
    }

    /** The translation key for the kind of subject: the `_bank_account` sibling where the wording differs. */
    private static function variant(string $key, VerificationSubjectKind $kind): string
    {
        return VerificationSubjectKind::BankAccount === $kind && \in_array($key, self::BANK_ACCOUNT_VARIANTS, true) ? $key . '_bank_account' : $key;
    }

    /** Whether a failure of this outcome adds its error category: only the generic "could not" messages do. */
    private static function beginShowsCategory(BeginVerificationOutcome $outcome): bool
    {
        return match ($outcome) {
            BeginVerificationOutcome::Configuration, BeginVerificationOutcome::Failed => true,
            BeginVerificationOutcome::Ready, BeginVerificationOutcome::Resumed, BeginVerificationOutcome::AlreadyVerified,
            BeginVerificationOutcome::FeatureOff, BeginVerificationOutcome::NoRefusal, BeginVerificationOutcome::ProfileChanged => false,
        };
    }

    /** Whether a failure of this outcome adds its error category: only the generic "could not" message does. */
    private static function sendShowsCategory(SendCodeOutcome $outcome): bool
    {
        return match ($outcome) {
            SendCodeOutcome::Failed => true,
            SendCodeOutcome::Sent, SendCodeOutcome::Resent, SendCodeOutcome::AlreadySent, SendCodeOutcome::NotAccepted,
            SendCodeOutcome::TooSoon, SendCodeOutcome::LimitReached, SendCodeOutcome::Busy, SendCodeOutcome::FlowInvalid,
            SendCodeOutcome::Refused => false,
        };
    }

    /** Whether a failure of this outcome adds its error category: only the generic and the uncertain messages do. */
    private static function confirmShowsCategory(ConfirmVerificationOutcome $outcome): bool
    {
        return match ($outcome) {
            ConfirmVerificationOutcome::Failed, ConfirmVerificationOutcome::Unknown => true,
            ConfirmVerificationOutcome::Verified, ConfirmVerificationOutcome::AlreadyVerified, ConfirmVerificationOutcome::InvalidCode,
            ConfirmVerificationOutcome::ChallengeExpired, ConfirmVerificationOutcome::PinRequired, ConfirmVerificationOutcome::PinBlocked,
            ConfirmVerificationOutcome::PinAttemptsUsedUp, ConfirmVerificationOutcome::PinLimitReached, ConfirmVerificationOutcome::PinLimitUnavailable,
            ConfirmVerificationOutcome::Busy, ConfirmVerificationOutcome::StatementRequired, ConfirmVerificationOutcome::CodeMissing,
            ConfirmVerificationOutcome::Rejected, ConfirmVerificationOutcome::FlowInvalid => false,
        };
    }

    /** @return 'success'|'warning'|'error' */
    private static function beginType(BeginVerificationOutcome $outcome): string
    {
        return match ($outcome) {
            BeginVerificationOutcome::Ready, BeginVerificationOutcome::Resumed, BeginVerificationOutcome::AlreadyVerified => 'success',
            BeginVerificationOutcome::FeatureOff, BeginVerificationOutcome::NoRefusal, BeginVerificationOutcome::ProfileChanged => 'warning',
            BeginVerificationOutcome::Configuration, BeginVerificationOutcome::Failed => 'error',
        };
    }

    /** @return 'success'|'warning'|'error' */
    private static function sendType(SendCodeOutcome $outcome): string
    {
        return match ($outcome) {
            SendCodeOutcome::Sent, SendCodeOutcome::Resent => 'success',
            SendCodeOutcome::AlreadySent, SendCodeOutcome::TooSoon, SendCodeOutcome::Busy => 'warning',
            SendCodeOutcome::NotAccepted, SendCodeOutcome::LimitReached, SendCodeOutcome::FlowInvalid, SendCodeOutcome::Refused, SendCodeOutcome::Failed => 'error',
        };
    }

    /** @return 'success'|'warning'|'error' */
    private static function confirmType(ConfirmVerificationOutcome $outcome): string
    {
        return match ($outcome) {
            ConfirmVerificationOutcome::Verified, ConfirmVerificationOutcome::AlreadyVerified => 'success',
            ConfirmVerificationOutcome::ChallengeExpired, ConfirmVerificationOutcome::PinRequired, ConfirmVerificationOutcome::Busy,
            ConfirmVerificationOutcome::StatementRequired, ConfirmVerificationOutcome::Unknown => 'warning',
            ConfirmVerificationOutcome::InvalidCode, ConfirmVerificationOutcome::PinBlocked, ConfirmVerificationOutcome::PinAttemptsUsedUp,
            ConfirmVerificationOutcome::PinLimitReached, ConfirmVerificationOutcome::PinLimitUnavailable, ConfirmVerificationOutcome::CodeMissing, ConfirmVerificationOutcome::Rejected, ConfirmVerificationOutcome::FlowInvalid,
            ConfirmVerificationOutcome::Failed => 'error',
        };
    }
}
