<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What ReleaseEligibility says about releasing an `unknown` attempt now (R6 S3, E4–E6).
 *
 * @internal
 */
enum ReleaseVerdict: string
{
    /** A recent clean check (not_found / found_cancelled) supports the release. */
    case Verified = 'verified';

    /** No such check: the admin must declare they verified the Polkurier panel (force release). */
    case DeclarationRequired = 'declaration_required';

    /** The last check was ambiguous: no release until a new check. */
    case Blocked = 'blocked';

    /** The basis a release with this verdict is recorded with; null for Blocked. */
    public function basis(): ?ReleaseBasis
    {
        return match ($this) {
            self::Verified => ReleaseBasis::Verified,
            self::DeclarationRequired => ReleaseBasis::Declared,
            self::Blocked => null,
        };
    }
}
