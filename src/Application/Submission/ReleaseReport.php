<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Outcome of one "release" action, as shown to the admin (R6 S3, ADR-0013 D16).
 *
 * Built by ReleaseShipment and turned into a flash message by the Sylius admin presenter. `basis` says
 * whether the release rested on a recent clean check (Verified) or on the admin's declaration (Declared).
 *
 * @internal
 */
final class ReleaseReport
{
    /**
     * @param ReleaseOutcome      $outcome       what the action ended with
     * @param string              $correlationId id of this release in logs and in the attempt row
     * @param ReleaseRefusal|null $refusal       set for Refused only
     * @param ReleaseBasis|null   $basis         set for Released only
     */
    public function __construct(
        public readonly ReleaseOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?ReleaseRefusal $refusal = null,
        public readonly ?ReleaseBasis $basis = null,
    ) {
        if ((ReleaseOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused release carries a refusal reason, and it always does.');
        }
        if ((ReleaseOutcome::Released === $outcome) !== (null !== $basis)) {
            throw new \InvalidArgumentException('Only a release carries its basis, and it always does.');
        }
    }

    public static function refused(ReleaseRefusal $refusal, string $correlationId): self
    {
        return new self(ReleaseOutcome::Refused, $correlationId, $refusal);
    }
}
