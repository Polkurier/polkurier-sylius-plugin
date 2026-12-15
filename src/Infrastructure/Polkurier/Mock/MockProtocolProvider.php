<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\ProtocolBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\LabelBundleTargets;

/**
 * `get_protocol` of the default `mock` transport: a synthetic A4 PDF, one page per order, no network traffic (R7b and
 * R7b-P2, ADR-0033).
 *
 * The file says it is simulated and holds no recipient data, only the order number. To exercise the failure paths on
 * a dev installation, the frozen description of the create attempt (carried by the target) may hold one of these
 * markers, case-insensitive, checked in this order of precedence:
 *
 *  - `[mock:protocol-not-sent]` - TransportException before "sending": nothing left the process;
 *  - `[mock:protocol-broken]`   - TransportException MalformedResponse after "sending" (empty or non-PDF file);
 *  - `[mock:protocol-pending]`  - BusinessRejectionException after "sending" (no protocol: cancelled, unknown, no waybill).
 *
 * In a combined protocol the first two markers fail the whole call, while `[mock:protocol-pending]` only drops that
 * order, as the service silently skips it; when every order is dropped the call is a business rejection.
 *
 * Infrastructure adapter of the ProtocolProvider and ProtocolBundleProvider ports; collaborates with the fetch-protocol
 * use cases.
 *
 * @internal
 */
final class MockProtocolProvider implements ProtocolProvider, ProtocolBundleProvider
{
    public const MARKER_PROTOCOL_NOT_SENT = '[mock:protocol-not-sent]';

    public const MARKER_PROTOCOL_BROKEN = '[mock:protocol-broken]';

    public const MARKER_PROTOCOL_PENDING = '[mock:protocol-pending]';

    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument
    {
        self::failForMarkers(strtolower($target->description), $correlationId, true);

        return new LabelDocument(MockPdf::build([self::rowText($target->orderNumber)], MockPdf::A4), true);
    }

    public function fetchMany(ApiProfile $profile, array $targets, string $correlationId): LabelDocument
    {
        LabelBundleTargets::orderNumbers($targets, 'combined protocol', ProtocolBundleProvider::MAX_TARGETS);

        $descriptions = array_map(static fn (LabelTarget $target): string => strtolower($target->description), $targets);
        self::failForMarkers(implode("\n", $descriptions), $correlationId, false);

        $rows = [];
        foreach ($targets as $index => $target) {
            if (!str_contains($descriptions[$index], self::MARKER_PROTOCOL_PENDING)) {
                $rows[] = self::rowText($target->orderNumber);
            }
        }
        if ([] === $rows) {
            throw new BusinessRejectionException(ApiOperation::GetProtocol, true, $correlationId);
        }

        return new LabelDocument(MockPdf::build($rows, MockPdf::A4), true);
    }

    /**
     * Throws for the markers that fail a whole call, in their order of precedence. `[mock:protocol-pending]` fails a
     * single protocol only; in a combined one it just skips the order, as the service does.
     */
    private static function failForMarkers(string $descriptions, string $correlationId, bool $pendingFails): void
    {
        if (str_contains($descriptions, self::MARKER_PROTOCOL_NOT_SENT)) {
            throw new TransportException(ApiOperation::GetProtocol, false, $correlationId, TransportFailureKind::Network);
        }
        if (str_contains($descriptions, self::MARKER_PROTOCOL_BROKEN)) {
            throw new TransportException(ApiOperation::GetProtocol, true, $correlationId, TransportFailureKind::MalformedResponse);
        }
        if ($pendingFails && str_contains($descriptions, self::MARKER_PROTOCOL_PENDING)) {
            throw new BusinessRejectionException(ApiOperation::GetProtocol, true, $correlationId);
        }
    }

    private static function rowText(string $orderNumber): string
    {
        return 'SIMULATED PROTOCOL - Polkurier order ' . $orderNumber . ' - not a real shipment';
    }
}
