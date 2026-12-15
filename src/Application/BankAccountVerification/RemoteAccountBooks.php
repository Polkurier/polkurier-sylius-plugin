<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\PickupPoint\AccountCacheKey;
use Polkurier\SyliusPlugin\Application\Port\BankAccountVerification;
use Polkurier\SyliusPlugin\Application\Port\Result\RemoteAccountBook;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The Polkurier account book of a channel's active account, read for the verification status of the bank account list
 * (ADR-0021 W2).
 *
 * The book is read only where the list shows the verification at all: while VerificationAvailability::resolve()
 * reports the flag as Enabled for the channel (ADR-0022 D4). Otherwise forChannel() answers null without any call,
 * so with the flag off or unknown the port sees nothing but the `get_system_info` of the availability. Each channel
 * costs at most one `get_bank_accounts` per request (memoized until reset()); channels never share a book.
 *
 * A failed read gives null (the list falls back to the local marker) and a warning on the `polkurier` channel with
 * the channel, environment, host and correlation id only. It does not touch VerificationFeatureMemory: the flag was
 * read fine, so the column stays. Because the flag read succeeded just before, a failure here is most likely a slow
 * or failing `get_bank_accounts`; to keep a list page from waiting up to the request timeout on every view, a failure
 * suppresses further reads of that account's book for FAILURE_COOLDOWN_SECONDS (own key prefix in the pool of
 * VerificationFeatureMemory, no personal data). Pool failures are swallowed with a warning and do not suppress the read.
 *
 * Nothing is written on a GET: no entity, no remembered flag; the book itself is never cached, it holds full numbers.
 *
 * @internal
 */
final class RemoteAccountBooks implements ResetInterface
{
    /** How long a failed book read suppresses the next read for the same account. */
    public const FAILURE_COOLDOWN_SECONDS = 300;

    private const FAILURE_PREFIX = 'polkurier_sylius.bank_account_book_failed.v1';

    /** @var array<string, RemoteAccountBook|null> */
    private array $books = [];

    /**
     * @param VerificationAvailability $availability live flag and active profile per channel
     * @param BankAccountVerification  $verification port that reads the book
     * @param CacheItemPoolInterface   $pool         pool of the failure cooldown marker
     * @param string                   $transport    configured transport name (`mock` or `http`)
     * @param LoggerInterface          $logger       the `polkurier` channel
     */
    public function __construct(
        private readonly VerificationAvailability $availability,
        private readonly BankAccountVerification $verification,
        private readonly CacheItemPoolInterface $pool,
        private readonly string $transport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The account book of the channel's active Polkurier account, or null when the list must not or cannot use it.
     *
     * Null without any call unless the verification is Enabled for the channel; null after a failed read and while
     * its cooldown lasts. Memoized per channel until reset().
     *
     * @param string $channelCode channel of the listed bank accounts
     */
    public function forChannel(string $channelCode): ?RemoteAccountBook
    {
        if (!\array_key_exists($channelCode, $this->books)) {
            $this->books[$channelCode] = $this->read($channelCode);
        }

        return $this->books[$channelCode];
    }

    /**
     * Whether forChannel() already holds the book (or its absence) for the channel in this request, so asking again
     * costs no API call. A pure query for callers that release the session lock just before a live read.
     *
     * @param string $channelCode channel of the listed bank accounts
     */
    public function isLoaded(string $channelCode): bool
    {
        return \array_key_exists($channelCode, $this->books);
    }

    public function reset(): void
    {
        $this->books = [];
    }

    private function read(string $channelCode): ?RemoteAccountBook
    {
        if (VerificationAvailabilityState::Enabled !== $this->availability->resolve($channelCode)) {
            return null;
        }

        $profile = $this->availability->profile($channelCode);
        if (null === $profile || $this->isCoolingDown($profile)) {
            return null;
        }

        $correlationId = CorrelationId::generate();

        try {
            return $this->verification->accountBook($profile, $correlationId);
        } catch (PolkurierApiException $failure) {
            $this->logger->warning('Polkurier account book could not be read for the bank account list.', [
                'channel' => $channelCode,
                'environment' => $profile->getEnvironment()->value,
                'host' => $profile->getHost(),
                'correlation_id' => $failure->getCorrelationId(),
                'category' => $failure->getCategory()->value,
            ]);
            $this->markFailed($profile);

            return null;
        }
    }

    private function isCoolingDown(ApiProfile $profile): bool
    {
        try {
            return $this->pool->getItem($this->key($profile))->isHit();
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the Polkurier account book failure marker.', ['cache_exception' => $error::class]);

            return false;
        }
    }

    private function markFailed(ApiProfile $profile): void
    {
        try {
            $item = $this->pool->getItem($this->key($profile));
            $item->set(true);
            $item->expiresAfter(self::FAILURE_COOLDOWN_SECONDS);
            $this->pool->save($item);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not record the Polkurier account book failure marker.', ['cache_exception' => $error::class]);
        }
    }

    private function key(ApiProfile $profile): string
    {
        return AccountCacheKey::for(self::FAILURE_PREFIX, $this->transport, $profile);
    }
}
