<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\PickupPoint\AccountCacheKey;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Local memory of the Polkurier flag `features.bank_account_verification` per account (ADR-0021 W3).
 *
 * The flag is read by the verification flow (BeginBankAccountVerification) at no extra cost; this class keeps the
 * last answer so the bank account list and form can decide without an API call whether to offer the verification
 * (VerificationAvailability). Keys come from AccountCacheKey (transport, environment, API URL, login), so channels,
 * accounts, sandbox and production never see each other's entries. An entry lives RETENTION_SECONDS; a corrupt
 * or foreign-typed entry is a miss.
 *
 * Also keeps a failure marker per account: after a failed flag read the caller should not try again automatically
 * for FAILURE_COOLDOWN_SECONDS (isCoolingDown()). Both entries hold no personal data.
 *
 * Pool failures never reach the caller: they are logged as a warning with the exception class only.
 *
 * @internal
 */
final class VerificationFeatureMemory
{
    public const RETENTION_SECONDS = 30 * 86400;

    /** How long a failed flag read suppresses the automatic offer of the verification. */
    public const FAILURE_COOLDOWN_SECONDS = 300;

    private const FEATURE_PREFIX = 'polkurier_sylius.bank_verification_feature.v1';

    private const FAILURE_PREFIX = 'polkurier_sylius.bank_verification_feature_failed.v1';

    /**
     * @param string          $transport configured transport name (`mock` or `http`)
     * @param LoggerInterface $logger    receives a warning for each swallowed cache failure
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface $clock,
        private readonly string $transport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The last remembered flag value of the account.
     *
     * @return RememberedFeature|null null on a miss, a corrupt entry or a failing pool
     */
    public function find(ApiProfile $profile): ?RememberedFeature
    {
        try {
            $item = $this->pool->getItem($this->key(self::FEATURE_PREFIX, $profile));
            if (!$item->isHit()) {
                return null;
            }
            $data = $item->get();
            if (!\is_array($data) || !\is_bool($data['enabled'] ?? null) || !\is_int($data['checked_at'] ?? null)) {
                return null;
            }

            return new RememberedFeature($data['enabled'], (new \DateTimeImmutable())->setTimestamp($data['checked_at']));
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the remembered Polkurier bank account verification flag.', ['cache_exception' => $error::class]);

            return null;
        }
    }

    /**
     * Stores the flag value read just now and clears the failure marker.
     *
     * @param bool $enabled whether Polkurier reported the verification as available
     */
    public function remember(ApiProfile $profile, bool $enabled): void
    {
        try {
            $item = $this->pool->getItem($this->key(self::FEATURE_PREFIX, $profile));
            $item->set(['enabled' => $enabled, 'checked_at' => $this->clock->now()->getTimestamp()]);
            $item->expiresAfter(self::RETENTION_SECONDS);
            $this->pool->save($item);
            $this->pool->deleteItem($this->key(self::FAILURE_PREFIX, $profile));
        } catch (\Throwable $error) {
            // The flag was read; a lost entry only means the next page does not know it.
            $this->logger->warning('Could not remember the Polkurier bank account verification flag.', ['cache_exception' => $error::class]);
        }
    }

    /** Records that reading the flag failed; isCoolingDown() is true for FAILURE_COOLDOWN_SECONDS. */
    public function markFailed(ApiProfile $profile): void
    {
        try {
            $item = $this->pool->getItem($this->key(self::FAILURE_PREFIX, $profile));
            $item->set(true);
            $item->expiresAfter(self::FAILURE_COOLDOWN_SECONDS);
            $this->pool->save($item);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not record the Polkurier bank account verification failure marker.', ['cache_exception' => $error::class]);
        }
    }

    /**
     * Whether reading the flag failed within the last FAILURE_COOLDOWN_SECONDS.
     *
     * False when the pool fails: the offer only costs one explicit, user-triggered call on save.
     */
    public function isCoolingDown(ApiProfile $profile): bool
    {
        try {
            return $this->pool->getItem($this->key(self::FAILURE_PREFIX, $profile))->isHit();
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the Polkurier bank account verification failure marker.', ['cache_exception' => $error::class]);

            return false;
        }
    }

    private function key(string $prefix, ApiProfile $profile): string
    {
        return AccountCacheKey::for($prefix, $this->transport, $profile);
    }
}
