<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Port\Result\TwoFactorChallenge;

/**
 * State of one payout account verification between the admin's requests (ADR-0021 W3).
 *
 * Kept in the admin session as scalars between the statement page, the code page and the confirmation. It holds
 * what the next step needs and nothing secret: never the two-factor code, the PIN or the account number (every POST
 * reads the number from the draft again and compares fingerprints). The token id is stored because the next step
 * must send it; it expires within minutes and is useless without the code.
 *
 * The limits keep the merchant's account away from the API's own blocks: one live token at a time, a resend no
 * sooner than RESEND_AFTER_SECONDS after the last send, a few wrong codes per token (the API accepts about 11) and a
 * few registrations per flow, each of which sends a real SMS, and a few wrong PINs per flow, because the API's PIN
 * block covers the merchant's whole account.
 *
 * @internal
 */
final class VerificationFlow
{
    /** A flow older than this is dropped and must be started again. */
    public const TTL_SECONDS = 900;

    /** The API sends a code again no sooner than 60 s after the previous one. */
    public const RESEND_AFTER_SECONDS = 60;

    public const MAX_RESENDS = 3;

    public const MAX_INVALID_CODES = 5;

    public const MAX_REGISTERS = 5;

    /**
     * Wrong PINs per flow. Polkurier blocks bank account editing of the whole account (also in its own panel) after
     * 5 wrong PINs in 15 minutes and 15 a day, and a correct PIN does not reset the count; the flow stops well before.
     */
    public const MAX_INVALID_PINS = 3;

    private const FORMAT = \DATE_ATOM;

    /**
     * @param string                  $account            fingerprint of the Polkurier account and the canonical payout number
     * @param string                  $target             ConfirmationTarget key of the transport and account used
     * @param string                  $statementText      statement shown to the admin, verbatim from the API
     * @param int                     $statementVersion   its version, logged when accepted
     * @param bool                    $inBook             whether the number was in the account book at the start
     * @param bool                    $pinRequired        whether the PIN field is shown
     * @param bool                    $accepted           whether the admin ticked the statement
     * @param string|null             $challengeId        open two-factor token id
     * @param \DateTimeImmutable|null $challengeExpiresAt when that token expires
     * @param \DateTimeImmutable|null $challengeSentAt    when its code was last sent
     * @param int                     $resends            resends of the open token
     * @param int                     $invalidCodes       wrong codes for the open token
     * @param int                     $registers          tokens registered in this flow
     * @param \DateTimeImmutable      $startedAt          when the flow started
     * @param int                     $invalidPins        PINs the API refused as wrong in this flow
     */
    private function __construct(
        public readonly string $account,
        public readonly string $target,
        public readonly string $statementText,
        public readonly int $statementVersion,
        public readonly bool $inBook,
        public readonly bool $pinRequired,
        public readonly bool $accepted,
        public readonly ?string $challengeId,
        public readonly ?\DateTimeImmutable $challengeExpiresAt,
        public readonly ?\DateTimeImmutable $challengeSentAt,
        public readonly int $resends,
        public readonly int $invalidCodes,
        public readonly int $registers,
        public readonly \DateTimeImmutable $startedAt,
        public readonly int $invalidPins,
    ) {
    }

    /**
     * A new flow, before the statement is accepted.
     *
     * @param string             $account          see the constructor
     * @param string             $target           see the constructor
     * @param string             $statementText    statement text from the API
     * @param int                $statementVersion statement version from the API
     * @param bool               $inBook           whether the number is in the account book
     * @param bool               $pinRequired      whether the account needs the PIN to edit bank accounts
     * @param \DateTimeImmutable $now              start time
     */
    public static function start(string $account, string $target, string $statementText, int $statementVersion, bool $inBook, bool $pinRequired, \DateTimeImmutable $now): self
    {
        return new self($account, $target, $statementText, $statementVersion, $inBook, $pinRequired, false, null, null, null, 0, 0, 0, $now, 0);
    }

    /** Fingerprint of the Polkurier account (SubmissionAccountKey) and the canonical payout number. */
    public static function accountFingerprint(string $accountKey, string $canonicalNumber): string
    {
        return hash('sha256', $accountKey . "\0" . $canonicalNumber);
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $this->startedAt->getTimestamp() >= self::TTL_SECONDS;
    }

    /** Whether a token is open and still accepts codes. */
    public function hasLiveChallenge(\DateTimeImmutable $now): bool
    {
        return null !== $this->challengeId && null !== $this->challengeExpiresAt && $now < $this->challengeExpiresAt;
    }

    /** Whether a new token may be registered: none is live and the flow has registrations left. */
    public function canRegister(\DateTimeImmutable $now): bool
    {
        return !$this->hasLiveChallenge($now) && $this->registers < self::MAX_REGISTERS;
    }

    /** Whether the open token's code may be sent again now. */
    public function canResend(\DateTimeImmutable $now): bool
    {
        return $this->hasLiveChallenge($now) &&
            $this->resends < self::MAX_RESENDS &&
            null !== $this->challengeSentAt &&
            $now->getTimestamp() - $this->challengeSentAt->getTimestamp() >= self::RESEND_AFTER_SECONDS;
    }

    /** Seconds until a resend is allowed; 0 when it is allowed or impossible. */
    public function resendWaitSeconds(\DateTimeImmutable $now): int
    {
        if (!$this->hasLiveChallenge($now) || null === $this->challengeSentAt) {
            return 0;
        }

        return max(0, self::RESEND_AFTER_SECONDS - ($now->getTimestamp() - $this->challengeSentAt->getTimestamp()));
    }

    /** Whether the open token took too many wrong codes to be tried again. */
    public function isChallengeExhausted(): bool
    {
        return $this->invalidCodes >= self::MAX_INVALID_CODES;
    }

    /**
     * The same flow continued by a new start for the same account and target (the admin clicked "verify" again).
     *
     * Keeps the open token, the counters and the start time, so a second click neither resets the SMS limits nor
     * extends the flow's life. Takes what the fresh reads report: the statement, the book state and the PIN
     * requirement, which stays once seen (an answer of FORBIDDEN outranks a later read). The acceptance survives
     * only while the statement version is the one the admin accepted.
     *
     * @param string $statementText    statement text from the fresh read
     * @param int    $statementVersion its version
     * @param bool   $inBook           whether the number is in the account book now
     * @param bool   $pinRequired      whether the fresh read reports the PIN requirement
     */
    public function resumedWith(string $statementText, int $statementVersion, bool $inBook, bool $pinRequired): self
    {
        return new self(
            $this->account,
            $this->target,
            $statementText,
            $statementVersion,
            $inBook,
            $this->pinRequired || $pinRequired,
            $this->accepted && $statementVersion === $this->statementVersion,
            $this->challengeId,
            $this->challengeExpiresAt,
            $this->challengeSentAt,
            $this->resends,
            $this->invalidCodes,
            $this->registers,
            $this->startedAt,
            $this->invalidPins,
        );
    }

    public function withAccepted(): self
    {
        return $this->with(['accepted' => true]);
    }

    /** The statement must be accepted again (the API answered BANK_ACCOUNT_OWNERSHIP_STATEMENT_REQUIRED). */
    public function withoutAcceptance(): self
    {
        return $this->with(['accepted' => false]);
    }

    public function withPinRequired(): self
    {
        return $this->with(['pinRequired' => true]);
    }

    /** A freshly registered token; its wrong-code count starts again. */
    public function withChallenge(TwoFactorChallenge $challenge, \DateTimeImmutable $now): self
    {
        return $this->with([
            'challengeId' => $challenge->id,
            'challengeExpiresAt' => $challenge->expiresAt,
            'challengeSentAt' => $now,
            'resends' => 0,
            'invalidCodes' => 0,
            'registers' => $this->registers + 1,
        ]);
    }

    /** The open token's code was sent again; a resend never extends the expiry. */
    public function withResent(TwoFactorChallenge $challenge, \DateTimeImmutable $now): self
    {
        $expiresAt = null === $this->challengeExpiresAt ? $challenge->expiresAt : min($this->challengeExpiresAt, $challenge->expiresAt);

        return $this->with(['challengeExpiresAt' => $expiresAt, 'challengeSentAt' => $now, 'resends' => $this->resends + 1]);
    }

    /**
     * A registration left the plugin but gave no usable token (refused, failed or unanswered): it still counts
     * against MAX_REGISTERS, because the API may have opened a token and sent an SMS.
     */
    public function withRegisterAttempt(): self
    {
        return $this->with(['registers' => $this->registers + 1]);
    }

    /**
     * A resend left the plugin but its answer is unusable: it still counts against MAX_RESENDS and restarts the
     * interval, because the API may have sent the SMS.
     *
     * @param \DateTimeImmutable $now when the resend was sent
     */
    public function withResendAttempt(\DateTimeImmutable $now): self
    {
        return $this->with(['challengeSentAt' => $now, 'resends' => $this->resends + 1]);
    }

    /** The API refused a PIN that was sent (FORBIDDEN); the count belongs to the flow, not to the token. */
    public function withInvalidPin(): self
    {
        return $this->with(['invalidPins' => $this->invalidPins + 1]);
    }

    /** Whether the flow took MAX_INVALID_PINS wrong PINs, so no further PIN may be sent from it. */
    public function arePinAttemptsUsedUp(): bool
    {
        return $this->invalidPins >= self::MAX_INVALID_PINS;
    }

    public function withInvalidCode(): self
    {
        return $this->with(['invalidCodes' => $this->invalidCodes + 1]);
    }

    /** The open token is dropped (expired, exhausted or refused); a new one must be registered. */
    public function withoutChallenge(): self
    {
        return $this->with(['challengeId' => null, 'challengeExpiresAt' => null, 'challengeSentAt' => null, 'resends' => 0, 'invalidCodes' => 0]);
    }

    /**
     * Scalars for the admin session.
     *
     * @return array<string, scalar|null>
     */
    public function toArray(): array
    {
        return [
            'account' => $this->account,
            'target' => $this->target,
            'statement_text' => $this->statementText,
            'statement_version' => $this->statementVersion,
            'in_book' => $this->inBook,
            'pin_required' => $this->pinRequired,
            'accepted' => $this->accepted,
            'challenge_id' => $this->challengeId,
            'challenge_expires_at' => $this->challengeExpiresAt?->format(self::FORMAT),
            'challenge_sent_at' => $this->challengeSentAt?->format(self::FORMAT),
            'resends' => $this->resends,
            'invalid_codes' => $this->invalidCodes,
            'registers' => $this->registers,
            'started_at' => $this->startedAt->format(self::FORMAT),
            'invalid_pins' => $this->invalidPins,
        ];
    }

    /**
     * The flow stored by toArray(), or null for anything else (missing keys, wrong types, a foreign shape).
     *
     * @param mixed $data whatever the session holds under the flow's key
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!\is_array($data)) {
            return null;
        }

        $string = static fn (string $key): ?string => isset($data[$key]) && \is_string($data[$key]) && '' !== $data[$key] ? $data[$key] : null;
        $int = static fn (string $key): ?int => isset($data[$key]) && \is_int($data[$key]) && $data[$key] >= 0 ? $data[$key] : null;
        $bool = static fn (string $key): ?bool => isset($data[$key]) && \is_bool($data[$key]) ? $data[$key] : null;
        $date = static function (?string $value): ?\DateTimeImmutable {
            if (null === $value) {
                return null;
            }
            $parsed = \DateTimeImmutable::createFromFormat(self::FORMAT, $value);

            return false === $parsed ? null : $parsed;
        };

        $account = $string('account');
        $target = $string('target');
        $text = $string('statement_text');
        $version = $int('statement_version');
        $inBook = $bool('in_book');
        $pinRequired = $bool('pin_required');
        $accepted = $bool('accepted');
        $resends = $int('resends');
        $invalidCodes = $int('invalid_codes');
        $registers = $int('registers');
        $startedAt = $date($string('started_at'));
        $invalidPins = $int('invalid_pins');
        if (null === $account || null === $target || null === $text || null === $version || null === $inBook || null === $pinRequired ||
            null === $accepted || null === $resends || null === $invalidCodes || null === $registers || null === $startedAt || null === $invalidPins) {
            return null;
        }

        $challengeId = $string('challenge_id');
        $expiresAt = $date($string('challenge_expires_at'));
        $sentAt = $date($string('challenge_sent_at'));
        if ((null === $challengeId) !== (null === $expiresAt) || (null === $challengeId) !== (null === $sentAt)) {
            return null;
        }

        return new self($account, $target, $text, $version, $inBook, $pinRequired, $accepted, $challengeId, $expiresAt, $sentAt, $resends, $invalidCodes, $registers, $startedAt, $invalidPins);
    }

    /**
     * @param array{accepted?: bool, pinRequired?: bool, challengeId?: ?string, challengeExpiresAt?: ?\DateTimeImmutable, challengeSentAt?: ?\DateTimeImmutable, resends?: int, invalidCodes?: int, registers?: int, invalidPins?: int} $changes
     */
    private function with(array $changes): self
    {
        return new self(
            $this->account,
            $this->target,
            $this->statementText,
            $this->statementVersion,
            $this->inBook,
            $changes['pinRequired'] ?? $this->pinRequired,
            $changes['accepted'] ?? $this->accepted,
            \array_key_exists('challengeId', $changes) ? $changes['challengeId'] : $this->challengeId,
            \array_key_exists('challengeExpiresAt', $changes) ? $changes['challengeExpiresAt'] : $this->challengeExpiresAt,
            \array_key_exists('challengeSentAt', $changes) ? $changes['challengeSentAt'] : $this->challengeSentAt,
            $changes['resends'] ?? $this->resends,
            $changes['invalidCodes'] ?? $this->invalidCodes,
            $changes['registers'] ?? $this->registers,
            $this->startedAt,
            $changes['invalidPins'] ?? $this->invalidPins,
        );
    }
}
