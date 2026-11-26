<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of one "check in Polkurier" action, as shown to the admin (R6 S3, ADR-0013).
 *
 * Built by ReconcileShipment and turned into a flash message by the Sylius admin presenter. Holds no
 * recipient data and no API text. `orderNumbers` lists, for Ambiguous only, up to five Polkurier order
 * numbers so the admin can look them up in the panel; they go to the flash and the log, never to the
 * attempt row.
 *
 * @internal
 */
final class ReconcileReport
{
    /** Most order numbers an ambiguous report carries. */
    public const MAX_ORDER_NUMBERS = 5;

    /** @var list<string> */
    public readonly array $orderNumbers;

    /**
     * @param ReconcileOutcome      $outcome       what the action ended with
     * @param string                $correlationId id of this check in logs and in the attempt row
     * @param ReconcileRefusal|null $refusal       set for Refused only
     * @param AttemptFailure|null   $failure       set for Failed only
     * @param SubmittedOrder|null   $order         set for Reconciled only: the order found and recorded
     * @param list<string>          $orderNumbers  Ambiguous only: order numbers found (at most MAX_ORDER_NUMBERS kept)
     * @param ApiEnvironment|null   $environment   environment of the recorded attempt, when known
     * @param bool                  $simulated     whether the mock transport answered
     */
    public function __construct(
        public readonly ReconcileOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?ReconcileRefusal $refusal = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?SubmittedOrder $order = null,
        array $orderNumbers = [],
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
    ) {
        if ((ReconcileOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused check carries a refusal reason, and it always does.');
        }
        if ((ReconcileOutcome::Failed === $outcome) !== (null !== $failure)) {
            throw new \InvalidArgumentException('Only a failed check carries a failure, and it always does.');
        }
        if ((ReconcileOutcome::Reconciled === $outcome) !== (null !== $order)) {
            throw new \InvalidArgumentException('Only a reconciled check carries the order, and it always does.');
        }
        if ([] !== $orderNumbers && ReconcileOutcome::Ambiguous !== $outcome) {
            throw new \InvalidArgumentException('Only an ambiguous check lists order numbers.');
        }
        $this->orderNumbers = array_slice(array_values($orderNumbers), 0, self::MAX_ORDER_NUMBERS);
    }

    /**
     * @param string $correlationId id of the log entry of the refusal
     */
    public static function refused(ReconcileRefusal $refusal, string $correlationId, ?ApiEnvironment $environment = null): self
    {
        return new self(ReconcileOutcome::Refused, $correlationId, $refusal, environment: $environment);
    }
}
