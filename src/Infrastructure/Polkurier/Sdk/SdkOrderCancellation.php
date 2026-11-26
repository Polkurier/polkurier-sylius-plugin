<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\OrderCancellation;
use Polkurier\SyliusPlugin\Application\Port\Query\CancellationTarget;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\Dto\Request\Order\CancelOrderMessage;
use Polkurier\Webservice\Dto\Response\Order\CancellationMessage;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OrderCancellation of the `http` transport: one `cancel_order` call for one order number (R6b, ADR-0013 D4).
 *
 * Sits in the infrastructure layer behind the OrderCancellation port and is used only by the cancel-shipment
 * use case, which records its intent before calling. The call goes through SdkCallExecutor exactly once
 * (host allowlist, shared guard, sanitized error taxonomy) and is never retried: the service marks the order
 * cancelled before it calls the carrier, so an error after sending does not prove that nothing changed.
 *
 * The answer is untrusted. Only `cancellation: true` is success; anything else (another type of result, a
 * false or missing flag) is reported as a malformed response with requestSent true, so mayHaveBeenApplied()
 * is true and the caller records the cancellation as unknown. Logs carry the correlation id and operation
 * only; the target's description (mock-only) and every API text stay out of them.
 *
 * @internal
 */
final class SdkOrderCancellation implements OrderCancellation
{
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function cancel(ApiProfile $profile, CancellationTarget $target, string $correlationId): void
    {
        $result = $this->executor->execute(
            $profile,
            ApiOperation::CancelOrder,
            static fn (PolkurierWebservice $webservice): CancellationMessage => $webservice->orders()->cancelOrder(new CancelOrderMessage(orderNo: $target->orderNumber)),
            $correlationId,
        );

        if (!$result instanceof CancellationMessage || true !== $result->cancellation) {
            $this->logger->warning('Polkurier cancel_order response did not confirm the cancellation.', [
                'correlation_id' => $correlationId,
                'operation' => ApiOperation::CancelOrder->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
            ]);

            throw new TransportException(ApiOperation::CancelOrder, true, $correlationId, TransportFailureKind::MalformedResponse);
        }
    }
}
