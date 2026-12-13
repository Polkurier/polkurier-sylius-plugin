<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\UpdateCheck;

/**
 * A stable plugin release number `X.Y.Z` (ADR-0023 D4, D5).
 *
 * Releases of the plugin are tagged `X.Y.Z` only (ADR-0006), so anything else (branches such as `dev-main`, `0.4.x-dev`,
 * pre-releases, Composer's `1.0.0+no-version-set` of a root package, oversized or garbage strings from the release
 * source) is not a comparable version: fromString() returns null and the update check stays silent. A leading `v` is
 * accepted because Packagist may report tags that way; it is dropped from value.
 *
 * @internal
 */
final readonly class ReleaseVersion implements \Stringable
{
    private const MAX_LENGTH = 32;

    private function __construct(
        public string $value,
        private int $major,
        private int $minor,
        private int $patch,
    ) {
    }

    /**
     * @param string $version version string from Composer or the release source
     *
     * @return self|null null when the string is not a stable `X.Y.Z` release number
     */
    public static function fromString(string $version): ?self
    {
        if (\strlen($version) > self::MAX_LENGTH || 1 !== preg_match('/^v?(\d{1,6})\.(\d{1,6})\.(\d{1,6})$/D', $version, $match)) {
            return null;
        }

        return new self(\sprintf('%d.%d.%d', $match[1], $match[2], $match[3]), (int) $match[1], (int) $match[2], (int) $match[3]);
    }

    /**
     * The highest stable release among untrusted version strings.
     *
     * @param iterable<mixed> $versions raw values; non-strings and non-releases are skipped
     *
     * @return self|null null when none of them is a stable release
     */
    public static function highestOf(iterable $versions): ?self
    {
        $highest = null;
        foreach ($versions as $version) {
            $release = \is_string($version) ? self::fromString($version) : null;
            if (null !== $release && (null === $highest || $release->isNewerThan($highest))) {
                $highest = $release;
            }
        }

        return $highest;
    }

    /** Whether this release is strictly newer than the other one (numeric comparison, so 0.10.0 > 0.9.0). */
    public function isNewerThan(self $other): bool
    {
        return [$this->major, $this->minor, $this->patch] > [$other->major, $other->minor, $other->patch];
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
