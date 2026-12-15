<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Cancellation;

use Polkurier\SyliusPlugin\Application\Tracking\TrackingClear;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Result of AcknowledgeRemoteCancellation (R8 S7), turned into a flash message by the Sylius admin presenter.
 * Carries only codes, the correlation id and the order number; never recipient data or API texts.
 *
 * @internal
 */
final class AcknowledgeRemoteCancellationReport
{
    /**
     * @param string                                    $correlationId correlation id of the action, also in logs
     * @param AcknowledgeRemoteCancellationRefusal|null $refusal       why nothing was recorded; null when acknowledged
     * @param string|null                               $orderNumber   Polkurier order number, when known
     * @param TrackingClear|null                        $tracking      effect on the Sylius tracking code; only when acknowledged
     * @param bool                                      $detached      whether the order was a detached one (ADR-0024)
     * @param ApiEnvironment|null                       $environment   environment recorded on the shipment; only when acknowledged
     * @param bool                                      $simulated     whether the order was produced by the mock transport
     *
     * @throws \InvalidArgumentException when a refused report carries a tracking effect
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly ?AcknowledgeRemoteCancellationRefusal $refusal = null,
        public readonly ?string $orderNumber = null,
        public readonly ?TrackingClear $tracking = null,
        public readonly bool $detached = false,
        public readonly ?ApiEnvironment $environment = null,
        public readonly bool $simulated = false,
    ) {
        if (null !== $refusal && null !== $tracking) {
            throw new \InvalidArgumentException('Only an acknowledged cancellation clears the tracking code.');
        }
    }

    /**
     * Whether the order was moved to history.
     */
    public function isAcknowledged(): bool
    {
        return null === $this->refusal;
    }
}
