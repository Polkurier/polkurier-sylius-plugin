<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

/**
 * What an uncertain create_order outcome allows the admin to conclude from reconciliation (ADR-0029, K4).
 *
 * The API (K4 phase 1) calls the carrier before it saves the order. A plain uncertain failure is settled by get_orders:
 * a missing order, checked late enough, proves nothing was created. Two documented codes break that rule.
 * CARRIER_ERROR means Polkurier saved nothing and charged nothing, but the carrier may hold a shipment, so get_orders
 * can never settle it. ORDER_OUTCOME_UNKNOWN means the order may exist in Polkurier (check first), and when it is not
 * found the carrier may still hold a shipment. For both, a "not found" never verifies a release: the admin has to
 * declare that the carrier was checked. ReleaseEligibility, the submission page and the bulk presenter branch on it.
 *
 * Classification relies on the sanitized `error_code` of the last create_order attempt only; any other or missing code
 * keeps today's reconcile-first behaviour.
 *
 * @internal
 */
enum UnknownOutcomeKind: string
{
    public const CARRIER_ERROR_CODE = 'CARRIER_ERROR';

    public const ORDER_OUTCOME_UNKNOWN_CODE = 'ORDER_OUTCOME_UNKNOWN';

    /** Settled by get_orders as before: not found after the grace period verifies a release. */
    case Reconcilable = 'reconcilable';

    /** CARRIER_ERROR: nothing saved in Polkurier, carrier state unknown; get_orders cannot settle it. */
    case CarrierUnverified = 'carrier_unverified';

    /** ORDER_OUTCOME_UNKNOWN: check get_orders first; when not found the carrier may still hold a shipment. */
    case OutcomeUnknown = 'outcome_unknown';

    /**
     * Classifies the failure of the last create_order attempt.
     *
     * @param AttemptFailure|null $failure stored failure of that attempt; null for attempts without one
     */
    public static function ofFailure(?AttemptFailure $failure): self
    {
        return self::ofCode($failure?->apiErrorCode);
    }

    /**
     * Classifies a stored API error code (the bulk panel keeps only the code, not the failure).
     *
     * @param string|null $code sanitized `error_code` of the last create_order attempt; null or unrecognised means reconcilable
     */
    public static function ofCode(?string $code): self
    {
        return match ($code) {
            self::CARRIER_ERROR_CODE => self::CarrierUnverified,
            self::ORDER_OUTCOME_UNKNOWN_CODE => self::OutcomeUnknown,
            default => self::Reconcilable,
        };
    }

    /** Suffix of the `polkurier_sylius.shipment_create.*` flash key that words this kind of uncertain outcome. */
    public function flashKeySuffix(): string
    {
        return match ($this) {
            self::CarrierUnverified => 'unknown_carrier',
            self::OutcomeUnknown => 'unknown_outcome',
            self::Reconcilable => 'unknown',
        };
    }

    /** Whether a "not found" from get_orders may verify a release. */
    public function notFoundVerifies(): bool
    {
        return self::Reconcilable === $this;
    }

    /** Whether get_orders can still find the order, so the reconcile action is the first step. */
    public function lookupIsMeaningful(): bool
    {
        return self::CarrierUnverified !== $this;
    }
}
