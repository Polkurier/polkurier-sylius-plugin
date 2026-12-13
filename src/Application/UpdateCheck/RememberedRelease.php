<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

/**
 * What UpdateCheckMemory keeps about the published releases (ADR-0023).
 *
 * @internal
 */
final readonly class RememberedRelease
{
    /**
     * @param string|null             $latest      newest published stable release of the last successful read; null when it found none
     * @param \DateTimeImmutable|null $checkedAt   time of the last successful read; null when no read succeeded yet
     * @param \DateTimeImmutable      $attemptedAt time of the last read attempt, successful or not
     */
    public function __construct(
        public ?string $latest,
        public ?\DateTimeImmutable $checkedAt,
        public \DateTimeImmutable $attemptedAt,
    ) {
    }

    /** Whether the last attempt ended with a successful read (an attempt still running or failed counts as not). */
    public function lastAttemptSucceeded(): bool
    {
        return null !== $this->checkedAt && $this->checkedAt >= $this->attemptedAt;
    }
}
