<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\LabelProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * `get_label` of the default `mock` transport: a synthetic one-page PDF, no network traffic (R7, ADR-0015 Q7).
 *
 * The file says it is simulated and holds no recipient data, only the order number. To exercise the failure paths on
 * a dev installation, the frozen description of the create attempt (carried by the target) may hold one of these
 * markers, case-insensitive:
 *
 *  - `[mock:label-pending]`  - BusinessRejectionException after "sending" (label not ready, cancelled or unknown);
 *  - `[mock:label-broken]`   - TransportException MalformedResponse after "sending" (empty or undecodable file);
 *  - `[mock:label-not-sent]` - TransportException before "sending": nothing left the process;
 *  - `[mock:label-zpl]`      - UnsupportedLabelFormatException: the carrier is set to Zebra/ZPL on the account.
 *
 * Infrastructure adapter of the LabelProvider port; collaborates with the fetch-label use case.
 *
 * @internal
 */
final class MockLabelProvider implements LabelProvider
{
    public const MARKER_LABEL_PENDING = '[mock:label-pending]';

    public const MARKER_LABEL_BROKEN = '[mock:label-broken]';

    public const MARKER_LABEL_NOT_SENT = '[mock:label-not-sent]';

    public const MARKER_LABEL_ZPL = '[mock:label-zpl]';

    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument
    {
        $description = strtolower($target->description);
        if (str_contains($description, self::MARKER_LABEL_NOT_SENT)) {
            throw new TransportException(ApiOperation::GetLabel, false, $correlationId, TransportFailureKind::Network);
        }
        if (str_contains($description, self::MARKER_LABEL_BROKEN)) {
            throw new TransportException(ApiOperation::GetLabel, true, $correlationId, TransportFailureKind::MalformedResponse);
        }
        if (str_contains($description, self::MARKER_LABEL_PENDING)) {
            throw new BusinessRejectionException(ApiOperation::GetLabel, true, $correlationId);
        }
        if (str_contains($description, self::MARKER_LABEL_ZPL)) {
            throw new UnsupportedLabelFormatException($correlationId, UnsupportedLabelFormatException::FORMAT_ZPL);
        }

        return new LabelDocument(self::pdf('SIMULATED LABEL - Polkurier order ' . $target->orderNumber . ' - not a real shipment'), true);
    }

    /**
     * A minimal valid one-page PDF (A6) showing one line of ASCII text, with a correct cross-reference table.
     */
    private static function pdf(string $text): string
    {
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        $stream = sprintf('BT /F1 9 Tf 12 200 Td (%s) Tj ET', $text);
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 298 420] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            sprintf("<< /Length %d >>\nstream\n%s\nendstream", \strlen($stream), $stream),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = \strlen($pdf);
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $index + 1, $object);
        }
        $xref = \strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", \count($objects) + 1);
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", \count($objects) + 1, $xref);
    }
}
