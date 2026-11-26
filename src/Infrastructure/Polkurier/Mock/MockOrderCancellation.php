<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\OrderCancellation;
use Polkurier\SyliusPlugin\Application\Port\Query\CancellationTarget;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * `cancel_order` of the default `mock` transport: cancels nothing anywhere, no network traffic (R6b G13).
 *
 * Without a marker the cancellation succeeds. To exercise the failure paths on a dev installation, the frozen
 * description of the create attempt (carried by the target) may hold one of these markers, case-insensitive:
 *
 *  - `[mock:cancel-lost]`    - TransportException after "sending"; MockOrderQuery later finds the order cancelled;
 *  - `[mock:cancel-refused]` - BusinessRejectionException (sent, may have been applied); the order is still active;
 *  - `[mock:cancel-gone]`    - TransportException after "sending"; MockOrderQuery later finds nothing;
 *  - `[mock:cancel-not-sent]` - TransportException before "sending": nothing left the process.
 *
 * Infrastructure adapter of the OrderCancellation port; collaborates with the cancel-shipment use case, and
 * MockOrderQuery shares its markers.
 *
 * @internal
 */
final class MockOrderCancellation implements OrderCancellation
{
    public const MARKER_CANCEL_LOST = '[mock:cancel-lost]';

    public const MARKER_CANCEL_REFUSED = '[mock:cancel-refused]';

    public const MARKER_CANCEL_GONE = '[mock:cancel-gone]';

    public const MARKER_CANCEL_NOT_SENT = '[mock:cancel-not-sent]';

    public function cancel(ApiProfile $profile, CancellationTarget $target, string $correlationId): void
    {
        $description = strtolower($target->description);

        if (str_contains($description, self::MARKER_CANCEL_NOT_SENT)) {
            throw new TransportException(ApiOperation::CancelOrder, false, $correlationId, TransportFailureKind::Network);
        }
        if (str_contains($description, self::MARKER_CANCEL_LOST) || str_contains($description, self::MARKER_CANCEL_GONE)) {
            throw new TransportException(ApiOperation::CancelOrder, true, $correlationId, TransportFailureKind::Network);
        }
        if (str_contains($description, self::MARKER_CANCEL_REFUSED)) {
            throw new BusinessRejectionException(ApiOperation::CancelOrder, true, $correlationId);
        }
    }
}
