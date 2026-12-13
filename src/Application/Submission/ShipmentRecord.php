<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Status\ShipmentStatusSnapshot;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Read model of the active Polkurier shipment row once it has left the `draft` state (R6).
 *
 * Returned by ShipmentSubmissionStore::find() for rows in `submitting`, `created` or `unknown`, and since
 * R6b in `cancelling` or `cancel_unknown`; a `draft` row is read through ShipmentDraftStore instead. A
 * `submitting` row older than STALE_AFTER_SECONDS is treated as `unknown`: the process that sent the
 * request died or lost its answer, and the order may exist. Likewise a `cancelling` row whose cancellation
 * was requested more than STALE_AFTER_SECONDS ago is treated as `cancel_unknown`: the order may be
 * cancelled. A cancelled order is not an active row any more (it moves to an inactive history row and
 * the shipment returns to `draft`, ADR-0013 R6b G2).
 *
 * Since ADR-0024 a shipment may also hold detached orders: inactive rows of earlier orders that stay live
 * (`created`, `cancelling`, `cancel_unknown`) after the admin started an additional parcel. Such a row is read by
 * ShipmentSubmissionStore::lookupOrder() and detachedOrdersOf() and carries `detached` = true; find() and lookup()
 * only ever return the shipment's slot (the active row).
 *
 * @internal
 */
final class ShipmentRecord
{
    public const STATE_SUBMITTING = 'submitting';

    public const STATE_CREATED = 'created';

    public const STATE_UNKNOWN = 'unknown';

    /** R6b: the cancellation intent is recorded and `cancel_order` may be in flight. */
    public const STATE_CANCELLING = 'cancelling';

    /** R6b: `cancel_order` may have cancelled the order; a check or the admin's resolution decides. */
    public const STATE_CANCEL_UNKNOWN = 'cancel_unknown';

    public const STALE_AFTER_SECONDS = 120;

    /**
     * @param int                  $shipmentId            Sylius shipment id
     * @param string               $state                 one of the STATE_* constants
     * @param int                  $version               optimistic-lock version of the row
     * @param ApiEnvironment       $environment           environment the request went to
     * @param string               $serviceCode           Polkurier service sent
     * @param array<string, mixed> $requestSnapshot       frozen request, IBAN masked
     * @param string               $externalApplicationId external_application_id of the last attempt
     * @param string               $externalOrderId       external_order_id of the last attempt
     * @param string               $correlationId         correlation id of the last attempt
     * @param bool                 $simulated             whether the mock transport answered
     * @param \DateTimeImmutable   $submittedAt           when the last attempt was claimed
     * @param \DateTimeImmutable|null $resolvedAt         when the outcome was recorded
     * @param string|null          $orderNumber           Polkurier order number, `created` only
     * @param list<string>         $waybills              waybill numbers, `created` only
     * @param string|null          $trackingUrl           https tracking URL, `created` only
     * @param string|null          $shipmentCode          shipment code, `created` only
     * @param string|null          $consignId             GLS consign id, `created` only
     * @param int|null             $netPriceMinor         net price in grosze
     * @param int|null             $grossPriceMinor       gross price in grosze
     * @param int|null             $unpaidAmountMinor     amount still to pay in grosze
     * @param bool|null            $paid                  the API's `is_paid`
     * @param \DateTimeImmutable|null $cancelRequestedAt when the last cancellation intent was recorded, `cancelling` and `cancel_unknown` only (R6b)
     * @param ShipmentStatusSnapshot $status                 last known Polkurier status and the next automatic check, empty until the first check (R8)
     * @param bool                 $detached              true for a detached order (inactive row, ADR-0024), false for the shipment's slot
     * @param string|null          $requestFingerprint    fingerprint of the frozen request (ADR-0024 H9: compared with a new draft's request); null when not stored
     * @param string|null          $refusalText           cleaned API text of the last create_order refusal (ADR-0029), `unknown` rows; null otherwise
     */
    public function __construct(
        public readonly int $shipmentId,
        public readonly string $state,
        public readonly int $version,
        public readonly ApiEnvironment $environment,
        public readonly string $serviceCode,
        public readonly array $requestSnapshot,
        public readonly string $externalApplicationId,
        public readonly string $externalOrderId,
        public readonly string $correlationId,
        public readonly bool $simulated,
        public readonly \DateTimeImmutable $submittedAt,
        public readonly ?\DateTimeImmutable $resolvedAt = null,
        public readonly ?string $orderNumber = null,
        public readonly array $waybills = [],
        public readonly ?string $trackingUrl = null,
        public readonly ?string $shipmentCode = null,
        public readonly ?string $consignId = null,
        public readonly ?int $netPriceMinor = null,
        public readonly ?int $grossPriceMinor = null,
        public readonly ?int $unpaidAmountMinor = null,
        public readonly ?bool $paid = null,
        public readonly ?\DateTimeImmutable $cancelRequestedAt = null,
        public readonly ShipmentStatusSnapshot $status = new ShipmentStatusSnapshot(),
        public readonly bool $detached = false,
        public readonly ?string $requestFingerprint = null,
        public readonly ?string $refusalText = null,
    ) {
    }

    /**
     * The state to act on: `submitting` older than STALE_AFTER_SECONDS counts as `unknown`, and `cancelling`
     * requested longer than STALE_AFTER_SECONDS ago (or with no request time) counts as `cancel_unknown`.
     */
    public function effectiveState(\DateTimeImmutable $now): string
    {
        if (self::STATE_SUBMITTING === $this->state &&
            $now->getTimestamp() - $this->submittedAt->getTimestamp() > self::STALE_AFTER_SECONDS) {
            return self::STATE_UNKNOWN;
        }
        if (self::STATE_CANCELLING === $this->state &&
            (null === $this->cancelRequestedAt ||
             $now->getTimestamp() - $this->cancelRequestedAt->getTimestamp() > self::STALE_AFTER_SECONDS)) {
            return self::STATE_CANCEL_UNKNOWN;
        }

        return $this->state;
    }
}
