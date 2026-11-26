<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\OrderSubmission;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * `create_order` of the default `mock` transport: creates a deterministic fake order, no network traffic.
 *
 * The order number derives from the attempt's external order id, so the same attempt always yields
 * the same answer; there is one waybill (`MOCK` + 10 digits) and no tracking URL, prices follow
 * MockValuation and the result is flagged `simulated`. To exercise the failure paths on a dev
 * installation, put one of these markers (case-insensitive) in the parcel description (decision D12):
 *
 *  - `[mock:unknown]`  - TransportException (network) after "sending": outcome unknown;
 *  - `[mock:lost]`, `[mock:twins]`, `[mock:void]` - the same unknown outcome as `[mock:unknown]`; they differ
 *    only in what MockOrderQuery later finds (the order, two active orders, one cancelled order; E12);
 *  - `[mock:reject]`   - ValidationFailedException with VALIDATION_ERROR on `recipient.phone`: nothing stored;
 *  - `[mock:not-sent]` - TransportException before "sending": nothing left the process;
 *  - `[mock:label-delayed]` - the order is created, but without a waybill (delayed label); MockOrderQuery's status
 *    sync answers the waybill later (R8 S4).
 *
 * Application-layer port adapter; collaborates with the create-shipment use case, and MockOrderQuery shares
 * its markers and order numbers.
 *
 * @internal
 */
final class MockOrderSubmission implements OrderSubmission
{
    public const MARKER_UNKNOWN = '[mock:unknown]';

    public const MARKER_LOST = '[mock:lost]';

    public const MARKER_TWINS = '[mock:twins]';

    public const MARKER_VOID = '[mock:void]';

    public const MARKER_REJECT = '[mock:reject]';

    public const MARKER_NOT_SENT = '[mock:not-sent]';

    public const MARKER_LABEL_DELAYED = '[mock:label-delayed]';

    /**
     * The order number the mock assigns to an attempt, so MockOrderQuery can "find" the order it never confirmed.
     *
     * @param SubmissionIdentity $identity the attempt's external id pair
     * @param int                $position 1 for the order itself; 2 and up give further distinct numbers (twins)
     */
    public static function orderNumberFor(SubmissionIdentity $identity, int $position = 1): string
    {
        return sprintf('9%08d-%d', self::hashOf($identity) % 100_000_000, $position);
    }

    /** The waybill the mock assigns to an attempt (`MOCK` + 10 digits); position as in orderNumberFor(). */
    public static function waybillFor(SubmissionIdentity $identity, int $position = 1): string
    {
        return sprintf('MOCK%010d', self::hashOf($identity) + $position - 1);
    }

    private static function hashOf(SubmissionIdentity $identity): int
    {
        return crc32($identity->orderId);
    }

    public function submit(ApiProfile $profile, ShipmentRequest $request, SubmissionIdentity $identity, string $correlationId): SubmittedOrder
    {
        $description = strtolower($request->getDescription());

        if (str_contains($description, self::MARKER_NOT_SENT)) {
            throw new TransportException(ApiOperation::CreateOrder, false, $correlationId, TransportFailureKind::Network);
        }
        foreach ([self::MARKER_UNKNOWN, self::MARKER_LOST, self::MARKER_TWINS, self::MARKER_VOID] as $unknownMarker) {
            if (str_contains($description, $unknownMarker)) {
                throw new TransportException(ApiOperation::CreateOrder, true, $correlationId, TransportFailureKind::Network);
            }
        }
        if (str_contains($description, self::MARKER_REJECT)) {
            throw new ValidationFailedException(
                ApiOperation::CreateOrder,
                true,
                $correlationId,
                ValidationFailedException::NOTHING_STORED_ERROR_CODE,
                fieldPaths: ['recipient.phone'],
            );
        }

        $hash = self::hashOf($identity);
        $net = MockValuation::netMinor($request);
        $gross = (int) round($net * 1.23);

        return new SubmittedOrder(
            self::orderNumberFor($identity),
            str_contains($description, self::MARKER_LABEL_DELAYED) ? [] : [self::waybillFor($identity)],
            null,
            $net,
            $gross,
            $gross,
            false,
            simulated: true,
        );
    }
}
