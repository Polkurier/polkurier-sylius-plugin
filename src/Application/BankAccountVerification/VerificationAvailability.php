<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionAccountKey;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Judges from local memory whether the payout account verification can be offered for a channel (ADR-0021 W3).
 *
 * Used by the bank account list and form of the admin. It combines the order submission switch, the channel's
 * active profile and VerificationFeatureMemory. cached() and shouldOfferOnSave() never call the Polkurier API;
 * resolve() reads the flag live for the list (ADR-0022 D4) and memoizes the answer per channel until reset(), so the
 * grid column and its cells share one `get_system_info` per channel and request.
 *
 * @internal
 */
final class VerificationAvailability implements ResetInterface
{
    /** A flag read as off this recently is trusted; later the offer is made again to find out. */
    public const DISABLED_FRESH_SECONDS = 3600;

    /** @var array<string, VerificationAvailabilityState> */
    private array $resolved = [];

    /**
     * @param bool                         $submissionEnabled `polkurier_sylius.order_submission.enabled`
     * @param BankAccountVerification|null $verification      port read by resolve() to learn the flag; null makes resolve() local only
     */
    public function __construct(
        private readonly ApiProfileProvider $profileProvider,
        private readonly VerificationFeatureMemory $memory,
        private readonly ClockInterface $clock,
        private readonly bool $submissionEnabled,
        private readonly ?BankAccountVerification $verification = null,
    ) {
    }

    /**
     * The remembered availability of the channel's active account; never touches the API.
     *
     * @param string $channelCode channel whose active profile is judged
     */
    public function cached(string $channelCode): VerificationAvailabilityState
    {
        if (!$this->submissionEnabled) {
            return VerificationAvailabilityState::SubmissionDisabled;
        }

        $profile = $this->profile($channelCode);
        if (null === $profile) {
            return VerificationAvailabilityState::NotConfigured;
        }

        return $this->stateOf($this->memory->find($profile));
    }

    /**
     * The current availability of the channel's active account, read from Polkurier, for the bank account list.
     *
     * The list shows the verification only while Polkurier reports it as active (owner's requirement, ADR-0022 D4), so
     * remembered state is not trusted here: without submission or a profile the answer needs no API; while a failed
     * read cools down the answer is Unknown; otherwise exactly one `get_system_info` (statement()) is read and
     * remembered (for shouldOfferOnSave()), and a failure starts the cooldown and gives Unknown. The answer is memoized
     * per channel until reset(), so one request costs at most one read per channel. Without the API port the
     * remembered state is returned.
     *
     * @param string $channelCode channel whose active profile is judged
     */
    public function resolve(string $channelCode): VerificationAvailabilityState
    {
        return $this->resolved[$channelCode] ??= $this->read($channelCode);
    }

    /**
     * Whether resolve() already holds the answer for the channel in this request, so asking again costs no API call.
     *
     * A pure query for callers that must prepare for a live read (release the session lock) just before it happens;
     * it never reads anything itself.
     *
     * @param string $channelCode channel whose memoized answer is looked up
     */
    public function isResolved(string $channelCode): bool
    {
        return isset($this->resolved[$channelCode]);
    }

    /**
     * Whether Polkurier currently reports the verification as active for at least one of the channels; the bank
     * account list shows its verification column only then. Each channel is judged by resolve().
     *
     * @param iterable<string> $channelCodes channels whose bank accounts the list can show
     */
    public function enabledForAny(iterable $channelCodes): bool
    {
        foreach ($channelCodes as $channelCode) {
            if (VerificationAvailabilityState::Enabled === $this->resolve($channelCode)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The SubmissionAccountKey of the channel's active Polkurier account, or null when the channel has none; never
     * touches the API. Compared with the key stored in a bank account's local "verified" marker (ADR-0022 step 6).
     *
     * @param string $channelCode channel whose active profile is used
     */
    public function accountKey(string $channelCode): ?string
    {
        $profile = $this->profile($channelCode);

        return null === $profile ? null : SubmissionAccountKey::of($profile);
    }

    /**
     * Whether saving a bank account should offer the verification (statement and 2FA) right away.
     *
     * False without submission or configuration, for a flag read as off less than DISABLED_FRESH_SECONDS ago and
     * while a failed read cools down; true for unknown, enabled and stale-disabled flags.
     *
     * @param string $channelCode channel whose active profile is judged
     */
    public function shouldOfferOnSave(string $channelCode): bool
    {
        if (!$this->submissionEnabled) {
            return false;
        }

        $profile = $this->profile($channelCode);
        if (null === $profile) {
            return false;
        }

        if ($this->memory->isCoolingDown($profile)) {
            return false;
        }

        $remembered = $this->memory->find($profile);
        if (null !== $remembered && !$remembered->enabled) {
            return $this->clock->now()->getTimestamp() - $remembered->checkedAt->getTimestamp() >= self::DISABLED_FRESH_SECONDS;
        }

        return true;
    }

    public function reset(): void
    {
        $this->resolved = [];
    }

    private function read(string $channelCode): VerificationAvailabilityState
    {
        if (!$this->submissionEnabled) {
            return VerificationAvailabilityState::SubmissionDisabled;
        }

        $profile = $this->profile($channelCode);
        if (null === $profile) {
            return VerificationAvailabilityState::NotConfigured;
        }

        if (null === $this->verification) {
            return $this->stateOf($this->memory->find($profile));
        }

        if ($this->memory->isCoolingDown($profile)) {
            return VerificationAvailabilityState::Unknown;
        }

        try {
            $supported = $this->verification->statement($profile, CorrelationId::generate())->supported;
        } catch (PolkurierApiException) {
            $this->memory->markFailed($profile);

            return VerificationAvailabilityState::Unknown;
        }
        $this->memory->remember($profile, $supported);

        return $supported ? VerificationAvailabilityState::Enabled : VerificationAvailabilityState::Disabled;
    }

    private function stateOf(?RememberedFeature $remembered): VerificationAvailabilityState
    {
        return match (true) {
            null === $remembered => VerificationAvailabilityState::Unknown,
            $remembered->enabled => VerificationAvailabilityState::Enabled,
            default => VerificationAvailabilityState::Disabled,
        };
    }

    /**
     * The profile of the channel's active environment, without fallback (ADR-0007); never touches the API. Shared with
     * RemoteAccountBooks, so the account book is read for exactly the account whose flag was judged.
     *
     * @param string $channelCode channel whose active profile is wanted
     *
     * @return ApiProfile|null null when the channel has no complete profile for its active environment
     */
    public function profile(string $channelCode): ?ApiProfile
    {
        try {
            return $this->profileProvider->getProfile($channelCode, $this->profileProvider->getActiveEnvironment($channelCode));
        } catch (PolkurierApiException) {
            return null;
        }
    }
}
