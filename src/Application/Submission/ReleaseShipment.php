<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Use case behind the admin "release" action (R6 S3, D16, E5-E7): lets an admin abandon an `unknown`
 * `create_order` attempt so the shipment becomes a draft again, accepting that a duplicate order may follow.
 *
 * Lives in the Application layer between the Sylius admin POST action and ShipmentSubmissionStore::release().
 * It makes no API call. It takes the same per-shipment lock as CreateShipment and ReconcileShipment, requires
 * the admin's acknowledgement, and asks ReleaseEligibility whether the last check verifies the release, blocks
 * it or leaves it to the admin's declaration. The basis is recorded on the release row. Logs (channel
 * `polkurier`) carry ids and the basis, never request data, recipient data or API texts.
 *
 * @internal
 */
final class ReleaseShipment
{
    public function __construct(
        private readonly ShipmentSubmissionStore $store,
        private readonly ReleaseEligibility $eligibility,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Releases the `unknown` attempt, or explains why it did not; nothing is recorded on a refusal.
     *
     * @param int      $shipmentId             Sylius shipment id
     * @param string   $postedExternalOrderId  external_order_id the admin saw, which must still be the row's
     * @param bool     $acknowledged           the admin accepted that a duplicate order may be created
     * @param bool     $declared               the admin declared they verified the Polkurier panel (or, for
     *                                         CARRIER_ERROR / ORDER_OUTCOME_UNKNOWN, the carrier); used only when no
     *                                         verifying check exists, and always needed for those two codes
     * @param int|null $adminUserId            Sylius admin who released, recorded on the release row
     *
     * @return ReleaseReport outcome, refusal or basis, and the correlation id
     *
     * @throws \Throwable a failure of the store's write other than a lost race, after a critical log line
     */
    public function __invoke(int $shipmentId, string $postedExternalOrderId, bool $acknowledged, bool $declared, ?int $adminUserId): ReleaseReport
    {
        $correlationId = CorrelationId::generate();

        $lock = ShipmentLocks::operation($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(ReleaseRefusal::Busy, $shipmentId, $correlationId);
        }

        try {
            return $this->guardedRelease($shipmentId, $postedExternalOrderId, $acknowledged, $declared, $adminUserId, $correlationId);
        } finally {
            LockRelease::quietly($lock, $this->logger, $correlationId, $shipmentId);
        }
    }

    private function guardedRelease(int $shipmentId, string $postedExternalOrderId, bool $acknowledged, bool $declared, ?int $adminUserId, string $correlationId): ReleaseReport
    {
        $now = $this->clock->now();

        $record = $this->store->lookup($shipmentId)->record;
        if (null === $record || ShipmentRecord::STATE_UNKNOWN !== $record->effectiveState($now) || !hash_equals($record->externalOrderId, $postedExternalOrderId)) {
            return $this->refused(ReleaseRefusal::NotUnknown, $shipmentId, $correlationId);
        }
        if (!$acknowledged) {
            return $this->refused(ReleaseRefusal::NotAcknowledged, $shipmentId, $correlationId, $record->externalOrderId);
        }

        // One read of the create attempt's failure decides whether a "not found" may verify (ADR-0029, K4); a row
        // without a stored failure (stale `submitting`, older attempts) stays reconcilable.
        $kind = UnknownOutcomeKind::ofFailure($this->store->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::CreateOrder)?->failure);
        $verdict = $this->eligibility->verdict($record, $this->store->lastAttempt($shipmentId, $record->externalOrderId, AttemptOperation::GetOrders), $now, $kind);
        $basis = $verdict->basis();
        if (null === $basis) {
            return $this->refused(ReleaseRefusal::Blocked, $shipmentId, $correlationId, $record->externalOrderId, $kind);
        }
        if ($verdict->requiresDeclaration() && !$declared) {
            return $this->refused(
                ReleaseVerdict::CarrierDeclarationRequired === $verdict ? ReleaseRefusal::CarrierDeclarationMissing : ReleaseRefusal::DeclarationMissing,
                $shipmentId,
                $correlationId,
                $record->externalOrderId,
                $kind,
            );
        }

        try {
            $this->store->release($shipmentId, $record->externalOrderId, new ReleaseRecord($basis, $correlationId, $adminUserId, $now));
        } catch (SubmissionConflictException) {
            return $this->refused(ReleaseRefusal::Conflict, $shipmentId, $correlationId, $record->externalOrderId, $kind);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values. The attempt stays `unknown`.
            $this->logger->critical('Polkurier order release could not be recorded.', [
                'correlation_id' => $correlationId,
                'shipment_id' => $shipmentId,
                'external_order_id' => $record->externalOrderId,
                'basis' => $basis->value,
                'unknown_kind' => $kind->value,
                'exception_class' => get_debug_type($exception),
            ]);

            throw $exception;
        }

        $this->logger->warning('Polkurier order attempt released.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $record->externalOrderId,
            'outcome' => ReleaseOutcome::Released->value,
            'basis' => $basis->value,
            'unknown_kind' => $kind->value,
            'environment' => $record->environment->value,
        ]);

        return new ReleaseReport(ReleaseOutcome::Released, $correlationId, null, $basis, $kind);
    }

    private function refused(ReleaseRefusal $refusal, int $shipmentId, string $correlationId, ?string $externalOrderId = null, ?UnknownOutcomeKind $kind = null): ReleaseReport
    {
        $this->logger->info('Polkurier order release refused.', [
            'correlation_id' => $correlationId,
            'shipment_id' => $shipmentId,
            'external_order_id' => $externalOrderId,
            'outcome' => ReleaseOutcome::Refused->value,
            'refusal' => $refusal->value,
            'unknown_kind' => $kind?->value,
        ]);

        return ReleaseReport::refused($refusal, $correlationId, $kind ?? UnknownOutcomeKind::Reconcilable);
    }
}
