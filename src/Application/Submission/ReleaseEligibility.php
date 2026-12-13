<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * Pure rule deciding how an `unknown` attempt may be released (R6 S3, decisions D16, E4-E6).
 *
 * Lives in the Application layer and is shared by ReleaseShipment (which enforces it) and the admin release
 * confirmation page (which shows which form to offer). It looks only at the last `get_orders` check of the
 * attempt: a recent clean check (nothing found, or only cancelled orders) that started late enough for the
 * order to be visible to the API verifies the release; an ambiguous one blocks it; anything else leaves the
 * decision to the admin's declaration. For an outcome that get_orders cannot settle (UnknownOutcomeKind, ADR-0029 K4:
 * CARRIER_ERROR, ORDER_OUTCOME_UNKNOWN) a "not found" never verifies: the release is open at once but always needs the
 * declaration that the carrier was checked; an ambiguous check still blocks.
 *
 * @internal
 */
final class ReleaseEligibility
{
    /** How long a clean check keeps supporting a release (E5). */
    public const VERIFIED_FOR_SECONDS = 900;

    /**
     * @param int $minCheckDelaySeconds how long after the claim a check must have started to count: 0 for the
     *                                  mock transport, 300 for a real one, where the order may appear late
     */
    public function __construct(private readonly int $minCheckDelaySeconds)
    {
    }

    /**
     * @param ShipmentRecord     $record    the row, effectively `unknown`
     * @param AttemptRecord|null $lastCheck last `get_orders` attempt of the record's create attempt, if any
     * @param \DateTimeImmutable $now       current time
     * @param UnknownOutcomeKind $kind      what the last create_order failure says about reconciliation
     */
    public function verdict(ShipmentRecord $record, ?AttemptRecord $lastCheck, \DateTimeImmutable $now, UnknownOutcomeKind $kind): ReleaseVerdict
    {
        if (!$kind->notFoundVerifies()) {
            return AttemptResult::Ambiguous === $lastCheck?->result ? ReleaseVerdict::Blocked : ReleaseVerdict::CarrierDeclarationRequired;
        }

        if (null === $lastCheck) {
            return ReleaseVerdict::DeclarationRequired;
        }
        if (AttemptResult::Ambiguous === $lastCheck->result) {
            return ReleaseVerdict::Blocked;
        }
        if (!\in_array($lastCheck->result, [AttemptResult::NotFound, AttemptResult::FoundCancelled], true) || null === $lastCheck->finishedAt) {
            return ReleaseVerdict::DeclarationRequired;
        }

        $fresh = $lastCheck->finishedAt->getTimestamp() >= $now->getTimestamp() - self::VERIFIED_FOR_SECONDS;
        $late = $lastCheck->startedAt->getTimestamp() >= $record->submittedAt->getTimestamp() + $this->minCheckDelaySeconds;

        return $fresh && $late ? ReleaseVerdict::Verified : ReleaseVerdict::DeclarationRequired;
    }
}
