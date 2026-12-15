<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\AccountVerificationVerdict;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\RemoteAccountBooks;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailabilityState;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig helpers of the COD payout bank account list and the draft page.
 *
 * The filter masks an account number for lists and the draft page (ADR-0011 D7), a pure function of its input. The
 * function `polkurier_bank_verification_availability(channelCode)` tells the list whether to offer the payout account
 * verification (ADR-0022): it reads VerificationAvailability::resolve(), which reads the flag live with one
 * `get_system_info` per channel and request (shared with the grid that decides whether the column exists), and
 * memoizes the answer per channel, so a list of many accounts costs one read per channel.
 * `polkurier_bank_account_verified_at(account)` returns the date of the account's local "verified" marker when it matches
 * the channel's current Polkurier account (ADR-0022 step 6), with the account key memoized per channel too.
 * `polkurier_bank_account_verification_status(account)` is what the list cell renders (ADR-0021 W2): null (a dash)
 * unless the verification is Enabled for the account's channel, otherwise an AccountVerificationVerdict judged from
 * the channel's Polkurier account book (RemoteAccountBooks: one `get_bank_accounts` per channel and request, read only
 * while the flag is Enabled), the local marker and the transport. Full numbers from the book stay in PHP: the verdict
 * carries only the status and the local date. The memo is dropped on reset. Before a read that is not memoized yet (flag or book) the session lock is released
 * (ADR-0019 PERF-07), because the template may have reopened the session since the last read; nothing is cached across
 * requests. The services are optional so the filter
 * stays usable without them; without RemoteAccountBooks the book counts as unavailable.
 *
 * @internal
 */
final class BankAccountExtension extends AbstractExtension implements ResetInterface
{
    /** @var array<string, VerificationAvailabilityState> */
    private array $states = [];

    /** @var array<string, string|null> */
    private array $accountKeys = [];

    /**
     * @param VerificationAvailability|null $availability live verification flag and account key per channel
     * @param RemoteAccountBooks|null       $books        Polkurier account book per channel; null = book unavailable
     * @param bool                          $simulated    whether the transport is the stateless mock (local marker wins)
     * @param LiveSessionRelease|null       $sessionRelease releases the session lock before a live read; null = no release
     */
    public function __construct(
        private readonly ?VerificationAvailability $availability = null,
        private readonly ?RemoteAccountBooks $books = null,
        private readonly bool $simulated = false,
        private readonly ?LiveSessionRelease $sessionRelease = null,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('polkurier_sylius_mask_bank_account', $this->mask(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('polkurier_bank_verification_availability', $this->verificationAvailability(...)),
            new TwigFunction('polkurier_bank_account_verified_at', $this->verifiedAt(...)),
            new TwigFunction('polkurier_bank_account_verification_status', $this->verificationStatus(...)),
        ];
    }

    /**
     * @param string|null $number account number in any notation; null when the account has none
     *
     * @return string masked number, empty for null
     */
    public function mask(?string $number): string
    {
        return null === $number ? '' : BankAccountMask::mask($number);
    }

    /**
     * The current verification availability of a channel, read live from Polkurier once per request.
     *
     * @param string $channelCode channel of the bank account
     *
     * @throws \LogicException when the extension was built without VerificationAvailability
     */
    public function verificationAvailability(string $channelCode): VerificationAvailabilityState
    {
        $availability = $this->availability ?? throw new \LogicException('The verification availability is not wired.');

        if (!isset($this->states[$channelCode]) && !$availability->isResolved($channelCode)) {
            $this->sessionRelease?->release();
        }

        return $this->states[$channelCode] ??= $availability->resolve($channelCode);
    }

    /**
     * When the account was verified against the channel's current Polkurier account, or null when it was not.
     *
     * Reads only the local marker (ADR-0022 step 6) and the key of the channel's active profile, memoized per channel;
     * never calls the API. A marker of another login or environment (the channel was switched) does not count.
     *
     * @param BankAccountInterface $account account of the list row
     *
     * @throws \LogicException when the extension was built without VerificationAvailability
     */
    public function verifiedAt(BankAccountInterface $account): ?\DateTimeImmutable
    {
        $channelCode = $account->getChannel()?->getCode();
        if (null === $channelCode) {
            return null;
        }

        return $this->isVerifiedLocally($account, $channelCode) ? $account->getVerifiedAt() : null;
    }

    /**
     * The verification status of a list row, or null when the list must not show the verification for its channel.
     *
     * Null unless VerificationAvailability reports the flag as Enabled for the account's channel (ADR-0022 D4), so with
     * the flag off or unknown no account book is read. Otherwise the channel's account book (read once per channel and
     * request), the local marker of the current Polkurier account and the transport decide (AccountVerificationVerdict).
     * An account without a number counts as one whose book state is unavailable.
     *
     * @param BankAccountInterface $account account of the list row
     *
     * @throws \LogicException when the extension was built without VerificationAvailability
     */
    public function verificationStatus(BankAccountInterface $account): ?AccountVerificationVerdict
    {
        $channelCode = $account->getChannel()?->getCode();
        if (null === $channelCode || VerificationAvailabilityState::Enabled !== $this->verificationAvailability($channelCode)) {
            return null;
        }

        if (null !== $this->books && !$this->books->isLoaded($channelCode)) {
            $this->sessionRelease?->release();
        }
        $book = $this->books?->forChannel($channelCode);
        $number = $account->getNumber();
        $remote = null !== $book && null !== $number && '' !== $number
            ? $book->stateOf(new PayoutAccount($number, (string) $account->getName()))
            : null;
        $locallyVerified = $this->isVerifiedLocally($account, $channelCode);

        return AccountVerificationVerdict::of($remote, $locallyVerified, $account->getVerifiedAt(), $this->simulated);
    }

    public function reset(): void
    {
        $this->states = [];
        $this->accountKeys = [];
    }

    /**
     * @throws \LogicException when the extension was built without VerificationAvailability
     */
    private function isVerifiedLocally(BankAccountInterface $account, string $channelCode): bool
    {
        $availability = $this->availability ?? throw new \LogicException('The verification availability is not wired.');
        if (!\array_key_exists($channelCode, $this->accountKeys)) {
            $this->accountKeys[$channelCode] = $availability->accountKey($channelCode);
        }
        $key = $this->accountKeys[$channelCode];

        return null !== $key && $account->isVerifiedFor($key);
    }
}
