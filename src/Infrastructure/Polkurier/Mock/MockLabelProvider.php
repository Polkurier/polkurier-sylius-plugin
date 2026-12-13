<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\LabelBundleTargets;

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
 * A combined label (ADR-0028 K14) is one PDF with one page per order. As the service does for several numbers, an
 * order marked `[mock:label-pending]` is skipped silently (no page, no error), and only when every order is skipped
 * the call is a BusinessRejectionException ("no labels to fetch"). The other markers fail the whole call as for a
 * single label, `[mock:label-not-sent]` first.
 *
 * Infrastructure adapter of the LabelProvider and LabelBundleProvider ports; collaborates with the fetch-label and
 * fetch-label-bundle use cases.
 *
 * @internal
 */
final class MockLabelProvider implements LabelProvider, LabelBundleProvider
{
    public const MARKER_LABEL_PENDING = '[mock:label-pending]';

    public const MARKER_LABEL_BROKEN = '[mock:label-broken]';

    public const MARKER_LABEL_NOT_SENT = '[mock:label-not-sent]';

    public const MARKER_LABEL_ZPL = '[mock:label-zpl]';

    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument
    {
        self::failForMarkers(strtolower($target->description), $correlationId, true);

        return new LabelDocument(self::pdf([self::pageText($target->orderNumber)]), true);
    }

    public function fetchMany(ApiProfile $profile, array $targets, string $correlationId): LabelDocument
    {
        LabelBundleTargets::orderNumbers($targets);

        $descriptions = array_map(static fn (LabelTarget $target): string => strtolower($target->description), $targets);
        self::failForMarkers(implode("\n", $descriptions), $correlationId, false);

        $pages = [];
        foreach ($targets as $index => $target) {
            if (!str_contains($descriptions[$index], self::MARKER_LABEL_PENDING)) {
                $pages[] = self::pageText($target->orderNumber);
            }
        }
        if ([] === $pages) {
            throw new BusinessRejectionException(ApiOperation::GetLabel, true, $correlationId);
        }

        return new LabelDocument(self::pdf($pages), true);
    }

    /**
     * Throws for the markers that fail a whole call, in their order of precedence. `[mock:label-pending]` fails a
     * single label only; in a combined one it just skips the order.
     */
    private static function failForMarkers(string $descriptions, string $correlationId, bool $pendingFails): void
    {
        if (str_contains($descriptions, self::MARKER_LABEL_NOT_SENT)) {
            throw new TransportException(ApiOperation::GetLabel, false, $correlationId, TransportFailureKind::Network);
        }
        if (str_contains($descriptions, self::MARKER_LABEL_BROKEN)) {
            throw new TransportException(ApiOperation::GetLabel, true, $correlationId, TransportFailureKind::MalformedResponse);
        }
        if ($pendingFails && str_contains($descriptions, self::MARKER_LABEL_PENDING)) {
            throw new BusinessRejectionException(ApiOperation::GetLabel, true, $correlationId);
        }
        if (str_contains($descriptions, self::MARKER_LABEL_ZPL)) {
            throw new UnsupportedLabelFormatException($correlationId, UnsupportedLabelFormatException::FORMAT_ZPL);
        }
    }

    private static function pageText(string $orderNumber): string
    {
        return 'SIMULATED LABEL - Polkurier order ' . $orderNumber . ' - not a real shipment';
    }

    /**
     * A minimal valid PDF with one A6 page per text, each showing one line of ASCII text, with a correct
     * cross-reference table. Objects: catalog, page tree, a page and its content per text, the font last.
     *
     * @param non-empty-list<string> $texts
     */
    private static function pdf(array $texts): string
    {
        $font = 3 + 2 * \count($texts);
        $kids = [];
        $pageObjects = [];
        foreach ($texts as $index => $text) {
            $page = 3 + 2 * $index;
            $kids[] = $page . ' 0 R';
            $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
            $stream = sprintf('BT /F1 9 Tf 12 200 Td (%s) Tj ET', $text);
            $pageObjects[] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 298 420] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R >> >> >>', $page + 1, $font);
            $pageObjects[] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", \strlen($stream), $stream);
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), \count($texts)),
            ...$pageObjects,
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
