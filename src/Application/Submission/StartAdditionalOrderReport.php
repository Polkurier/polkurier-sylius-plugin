<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Outcome of one "additional parcel" action (ADR-0024), turned into a flash message by the Sylius admin layer.
 *
 * Built by StartAdditionalOrder. Carries only the outcome, the refusal reason, the correlation id and the identifiers
 * of the detached order; never recipient data or API texts.
 *
 * @internal
 */
final class StartAdditionalOrderReport
{
    /**
     * @param StartAdditionalOrderOutcome      $outcome         what the action ended with
     * @param string                           $correlationId   id of the action in logs and in the `detach` attempt row
     * @param StartAdditionalOrderRefusal|null $refusal         set for Refused only
     * @param string|null                      $externalOrderId external_order_id of the detached order; Started only
     * @param string|null                      $orderNumber     Polkurier number of the detached order, when known
     * @param ApiEnvironment|null              $environment     environment of the detached order; Started only
     * @param bool                             $simulated       whether the detached order was produced by the mock transport
     *
     * @throws \InvalidArgumentException when the refusal does not match the outcome or a refused report names a detached order
     */
    public function __construct(
        public readonly StartAdditionalOrderOutcome $outcome,
        public readonly string $correlationId,
        public readonly ?StartAdditionalOrderRefusal $refusal = null,
        public readonly ?string $externalOrderId = null,
        public readonly ?string $orderNumber = null,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
    ) {
        if ((StartAdditionalOrderOutcome::Refused === $outcome) !== (null !== $refusal)) {
            throw new \InvalidArgumentException('Only a refused action carries a refusal reason, and it always does.');
        }
        if ((StartAdditionalOrderOutcome::Started === $outcome) !== (null !== $externalOrderId)) {
            throw new \InvalidArgumentException('Only a started additional order names the detached order, and it always does.');
        }
    }

    /** Whether the order was detached and the shipment has a draft for the additional order. */
    public function isStarted(): bool
    {
        return StartAdditionalOrderOutcome::Started === $this->outcome;
    }
}
