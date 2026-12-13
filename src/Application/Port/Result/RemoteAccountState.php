<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port\Result;

/**
 * What the Polkurier account book says about one local payout account (ADR-0021 W3).
 *
 * `verified` comes from the same registry the create_order guard checks (API answer B1), so it is reliable for a
 * number that is in the book. A number outside the book has no readable state (no API method reads the registry,
 * B2): it reads as not verified here, and verifying it adds it to the book.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
final class RemoteAccountState
{
    /**
     * @param RemoteAccountRef|null $entry    the book entry with the same canonical number, or null when absent
     * @param bool                  $verified whether that entry is verified; always false without an entry
     */
    public function __construct(
        public readonly ?RemoteAccountRef $entry,
        public readonly bool $verified,
    ) {
        if ($verified && null === $entry) {
            throw new \InvalidArgumentException('Only a book entry can be known as verified.');
        }
    }

    public function isInBook(): bool
    {
        return null !== $this->entry;
    }
}
