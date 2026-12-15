<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The single place that turns a Polkurier PDF (label, combined labels, handover protocol) into the HTTP response of an
 * admin download action (ADR-0015 Q4, ADR-0033).
 *
 * Attachment only, no caching, no MIME sniffing and a sandbox policy in case a browser opens the file anyway: the
 * document may carry personal data. Used by DownloadShipmentLabelAction, DownloadDocumentBundleAction and
 * DownloadShipmentProtocolAction, so the headers cannot drift apart.
 *
 * @internal
 */
final class PdfAttachmentResponse
{
    private function __construct()
    {
    }

    /**
     * Builds the private, non-cacheable PDF attachment.
     *
     * @param LabelDocument $document the PDF, handed out from memory
     * @param string        $fileName download name; the caller guarantees it holds no unchecked data
     *
     * @return Response 200 with the PDF headers of ADR-0015 Q4
     */
    public static function create(LabelDocument $document, string $fileName): Response
    {
        $response = new Response($document->content(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            'Content-Length' => (string) $document->size(),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
