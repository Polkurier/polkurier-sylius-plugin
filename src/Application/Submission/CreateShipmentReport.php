<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of one "create shipment" action, as shown to the admin (R6, ADR-0013).
 *
 * Built by CreateShipment and turned into a flash message by the Sylius admin presenter. Holds no
 * request or recipient data and no API text: the outcome, the refusal reason, the sanitized failure,
 * the created order's identifiers and the correlation id that leads to the log entries.
 *
 * @internal
 */
final class CreateShipmentReport
{
    /**
     * @param CreateShipmentOutcome      $outcome         what the action ended with
     * @param string                     $correlationId   id of this attempt in logs and in the attempt row
     * @param CreateShipmentRefusal|null $refusal         set for Refused only
     * @param AttemptFailure|null        $failure         set for NotSent, Rejected and Unknown; for Refused only with Configuration or PickupCheckFailed
     * @param SubmittedOrder|null        $order           set for Created only
     * @param ApiEnvironment|null        $environment     environment of the profile used, when resolved
     * @param bool                       $simulated       whether the mock transport answered (or would have)
     * @param bool                       $unsaved         Created only: the order exists but recording it failed
     * @param string|null                $externalOrderId Created only: external_order_id sent with the order (ARCH-12 event)
     */
    public function __construct(
        public readonly CreateShipmentOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?CreateShipmentRefusal $refusal = null,
        public readonly ?AttemptFailure $failure = null,
        public readonly ?SubmittedOrder $order = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
        public readonly bool $unsaved = false,
        public readonly ?string $externalOrderId = null,
    ) {
        if ((CreateShipmentOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused attempt carries a refusal reason, and it always does.');
        }
        if ((CreateShipmentOutcome::Created === $outcome) !== (null !== $order)) {
            throw new \InvalidArgumentException('Only a created attempt carries the order, and it always does.');
        }
        if ($unsaved && CreateShipmentOutcome::Created !== $outcome) {
            throw new \InvalidArgumentException('Only a created order can be unsaved.');
        }
        if (null !== $externalOrderId && CreateShipmentOutcome::Created !== $outcome) {
            throw new \InvalidArgumentException('Only a created order carries its external_order_id.');
        }
        $failed = \in_array($outcome, [CreateShipmentOutcome::NotSent, CreateShipmentOutcome::Rejected, CreateShipmentOutcome::Unknown], true);
        $refusedWithFailure = \in_array($refusal, [CreateShipmentRefusal::Configuration, CreateShipmentRefusal::PickupCheckFailed], true);
        if (($failed || $refusedWithFailure) !== (null !== $failure)) {
            throw new \InvalidArgumentException('The failure is set exactly for a failed attempt or a refusal caused by a failure.');
        }
    }

    /**
     * @param string                     $correlationId   id of the log entry of the refusal
     */
    public static function refused(CreateShipmentRefusal $refusal, string $correlationId, ?AttemptFailure $failure = null, ?ApiEnvironment $environment = null): self
    {
        return new self(CreateShipmentOutcome::Refused, $correlationId, $refusal, $failure, null, $environment);
    }
}
