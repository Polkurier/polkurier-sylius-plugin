<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Local memory of the update check, one entry per installation and transport (ADR-0023 D3).
 *
 * Keeps the newest published release of the last successful read, its time and the time of the last attempt. The
 * attempt is recorded before the read, so concurrent page loads see it and do not read again (cheap stampede guard);
 * a failure keeps the last known release. The entry holds no personal or shop data and lives RETENTION_SECONDS.
 *
 * Pool failures never reach the caller: they are logged as a warning with the exception class only, like
 * VerificationFeatureMemory.
 *
 * @internal
 */
final class UpdateCheckMemory
{
    public const RETENTION_SECONDS = 30 * 86400;

    private const KEY_PREFIX = 'polkurier_sylius.plugin_update.v1';

    /**
     * @param string          $transport configured transport name (`mock` or `http`); mock and http never share the entry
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
     * @return RememberedRelease|null null on a miss, a corrupt entry or a failing pool
     */
    public function find(): ?RememberedRelease
    {
        try {
            $item = $this->pool->getItem($this->key());
            if (!$item->isHit()) {
                return null;
            }

            return self::decode($item->get());
        } catch (\Throwable $error) {
            $this->logger->warning('Could not read the remembered plugin update check.', ['cache_exception' => $error::class]);

            return null;
        }
    }

    /** Records that a read of the published releases starts now; the last known release is kept. */
    public function recordAttempt(): void
    {
        $remembered = $this->find();
        $this->store($remembered?->latest, $remembered?->checkedAt?->getTimestamp(), $this->clock->now()->getTimestamp());
    }

    /**
     * Records a successful read.
     *
     * @param ReleaseVersion|null $latest newest published stable release, null when the source lists none
     */
    public function recordSuccess(?ReleaseVersion $latest): void
    {
        $now = $this->clock->now()->getTimestamp();
        $attemptedAt = $this->find()?->attemptedAt->getTimestamp() ?? $now;
        $this->store($latest?->value, $now, min($attemptedAt, $now));
    }

    private function store(?string $latest, ?int $checkedAt, int $attemptedAt): void
    {
        try {
            $item = $this->pool->getItem($this->key());
            $item->set(['latest' => $latest, 'checked_at' => $checkedAt, 'attempted_at' => $attemptedAt]);
            $item->expiresAfter(self::RETENTION_SECONDS);
            $this->pool->save($item);
        } catch (\Throwable $error) {
            $this->logger->warning('Could not remember the plugin update check.', ['cache_exception' => $error::class]);
        }
    }

    private static function decode(mixed $data): ?RememberedRelease
    {
        if (!\is_array($data) || !\is_int($data['attempted_at'] ?? null)) {
            return null;
        }
        $latest = $data['latest'] ?? null;
        $checkedAt = $data['checked_at'] ?? null;
        if ((null !== $latest && (!\is_string($latest) || null === ReleaseVersion::fromString($latest))) || (null !== $checkedAt && !\is_int($checkedAt))) {
            return null;
        }

        return new RememberedRelease(
            $latest,
            null === $checkedAt ? null : (new \DateTimeImmutable())->setTimestamp($checkedAt),
            (new \DateTimeImmutable())->setTimestamp($data['attempted_at']),
        );
    }

    private function key(): string
    {
        return self::KEY_PREFIX . '.' . $this->transport;
    }
}
