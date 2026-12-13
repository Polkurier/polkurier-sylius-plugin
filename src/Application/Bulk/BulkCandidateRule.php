<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Bulk;

use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;

/**
 * Decides what the bulk review page may do with one shipment row (ADR-0028 K6, K7, K8).
 *
 * A pure rule in the Application layer: it takes what the page already knows (the built draft, the Sylius
 * eligibility, the effective state of the active Polkurier row, the live detached orders) and returns one
 * BulkCandidate. Precedence: a non-draft state wins, then closed eligibility, then a missing service, then the
 * conditions only the single confirm page can acknowledge, then errors, then warnings.
 *
 * @internal
 */
final class BulkCandidateRule
{
    /**
     * Classifies one row.
     *
     * @param ShipmentDraft|null $draft              the built draft, null when the row is not a draft (none is built then)
     * @param DraftEligibility   $eligibility        the Sylius order and shipment states rule
     * @param string|null        $effectiveState     ShipmentRecord::effectiveState() of the active row, null when no row exists (a draft)
     * @param int                $liveDetachedOrders live additional Polkurier orders beside the active one (ADR-0024)
     */
    public function classify(?ShipmentDraft $draft, DraftEligibility $eligibility, ?string $effectiveState, int $liveDetachedOrders): BulkCandidate
    {
        if (null !== $effectiveState) {
            return new BulkCandidate(match ($effectiveState) {
                ShipmentRecord::STATE_CREATED => BulkCandidateKind::Created,
                default => BulkCandidateKind::Pending,
            });
        }

        if (!$eligibility->isOpen() || null === $draft) {
            return new BulkCandidate(BulkCandidateKind::NotApplicable);
        }

        $errors = self::codes($draft->report->getErrors());
        $warnings = self::codes($draft->report->getWarnings());

        if (\in_array('courier:' . Problem::NOT_CONFIGURED, $errors, true)) {
            return new BulkCandidate(BulkCandidateKind::NotApplicable, $errors, $warnings);
        }

        if ($draft->isUnpaidWithoutCod() || $eligibility->isWarned() || $liveDetachedOrders > 0) {
            return new BulkCandidate(BulkCandidateKind::SingleOnly, $errors, $warnings);
        }

        if ([] !== $errors) {
            return new BulkCandidate(BulkCandidateKind::Incomplete, $errors, $warnings);
        }

        return new BulkCandidate([] === $warnings ? BulkCandidateKind::Ready : BulkCandidateKind::ReadyWithWarnings, [], $warnings);
    }

    /**
     * @param list<Problem> $problems
     *
     * @return list<string>
     */
    private static function codes(array $problems): array
    {
        return array_map(static fn (Problem $problem): string => $problem->path . ':' . $problem->code, $problems);
    }
}
