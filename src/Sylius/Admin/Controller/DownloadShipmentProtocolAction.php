<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Label\FetchProtocol;
use Polkurier\SyliusPlugin\Application\Label\LabelFetchOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelFetchPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "download the handover protocol" of a created Polkurier order (R7b, ADR-0033 P7, P10, P11).
 *
 * The twin of DownloadShipmentLabelAction: POST only, administrators only, with a CSRF token bound to the shipment id
 * (ShipmentDraftAccess) and its own prefix, so the label token does not open this route. It must see a submitted
 * shipment. The only field besides the token is the external_order_id the admin is looking at, which FetchProtocol
 * compares with the recorded one. Runs FetchProtocol once (one get_protocol call). A fetched protocol is answered with
 * the PDF from memory as a private, non-cacheable attachment (PdfAttachmentResponse); every other outcome flashes a
 * message (LabelFetchPresenter) and redirects (303) to the page of the order (ShipmentOrderPage). The file is neither
 * stored nor logged. Closes the session before the API call (ADR-0019 PERF-07); a flash reopens it.
 *
 * @internal
 */
final class DownloadShipmentProtocolAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_PROTOCOL_PREFIX;

    /** Seconds the request may run: one get_protocol call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly FetchProtocol $fetchProtocol,
        private readonly LabelFetchPresenter $presenter,
        private readonly ShipmentOrderPage $orderPage,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     *
     * @return Response the PDF attachment, or a 303 redirect to the order page with a flash message
     *
     * @throws NotFoundHttpException when the order of the shipment has no channel
     */
    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);
        $channelCode = $this->access->channelCodeOf($shipment);

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $this->sessionRelease->release();
        $report = ($this->fetchProtocol)($id, $channelCode, (string) $request->request->get('external_order_id'), AdminActor::idFrom($this->tokenStorage));
        if (LabelFetchOutcome::Fetched === $report->outcome && null !== $report->document && null !== $report->orderNumber) {
            return self::attachment($report->document, $report->orderNumber);
        }

        $result = $this->presenter->present($report);
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return $this->orderPage->redirect($id, (string) $request->request->get('external_order_id'), Response::HTTP_SEE_OTHER);
    }

    /**
     * The PDF as a download with the shared headers (PdfAttachmentResponse). The order number is checked against its
     * pattern before it names the file.
     */
    private static function attachment(LabelDocument $document, string $orderNumber): Response
    {
        $fileName = 1 === preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $orderNumber)
            ? \sprintf('polkurier-protocol-%s.pdf', $orderNumber)
            : 'polkurier-protocol.pdf';

        return PdfAttachmentResponse::create($document, $fileName);
    }
}
