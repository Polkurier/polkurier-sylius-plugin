<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

/**
 * Builder of the synthetic PDFs of the `mock` transport (labels, R7; handover protocols, R7b).
 *
 * A minimal valid PDF with one page per text, each showing one line of ASCII text, with a correct cross-reference
 * table. Used by MockLabelProvider (A6) and MockProtocolProvider (A4); holds no data of its own.
 *
 * @internal
 */
final class MockPdf
{
    /** A6 portrait in points. */
    public const A6 = [298, 420];

    /** A4 portrait in points. */
    public const A4 = [595, 842];

    /**
     * Builds the document. Objects: catalog, page tree, a page and its content per text, the font last.
     *
     * @param non-empty-list<string> $texts    one line of text per page
     * @param array{int, int}        $pageSize width and height in points
     *
     * @return string the PDF bytes
     */
    public static function build(array $texts, array $pageSize = self::A6): string
    {
        $font = 3 + 2 * \count($texts);
        $kids = [];
        $pageObjects = [];
        foreach ($texts as $index => $text) {
            $page = 3 + 2 * $index;
            $kids[] = $page . ' 0 R';
            $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
            $stream = sprintf('BT /F1 9 Tf 12 200 Td (%s) Tj ET', $text);
            $pageObjects[] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Contents %d 0 R /Resources << /Font << /F1 %d 0 R >> >> >>', $pageSize[0], $pageSize[1], $page + 1, $font);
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
