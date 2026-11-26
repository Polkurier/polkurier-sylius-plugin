<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Label\FetchLabel;
use Polkurier\SyliusPlugin\Application\Label\LabelFetchOutcome;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelFetchPresenter;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "download the label" of a created Polkurier order (R7 L3, ADR-0015 Q3/Q4).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it must see a
 * submitted shipment, because only a created order has a label. The only field besides the token is the
 * external_order_id the admin is looking at, which FetchLabel compares with the recorded one. Runs FetchLabel once
 * (one get_label call). A fetched label is answered with the PDF from memory as a private, non-cacheable attachment
 * that a browser never renders inline; every other outcome flashes a message and redirects (303) to the page of the
 * order. The file is neither stored nor logged.
 *
 * @internal
 */
final class DownloadShipmentLabelAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_label_';

    /** Seconds the request may run: one get_label call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly FetchLabel $fetchLabel,
        private readonly LabelFetchPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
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
        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $report = ($this->fetchLabel)($id, $channelCode, (string) $request->request->get('external_order_id'), $this->adminId());
        if (LabelFetchOutcome::Fetched === $report->outcome && null !== $report->document && null !== $report->orderNumber) {
            return self::attachment($report->document, $report->orderNumber);
        }

        $result = $this->presenter->present($report);
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse(
            $this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]),
            Response::HTTP_SEE_OTHER,
        );
    }

    /**
     * The PDF as a download (ADR-0015 Q4): attachment only, no caching, no MIME sniffing, and a sandbox policy in
     * case a browser opens it anyway. The order number is checked against its pattern before it names the file.
     */
    private static function attachment(LabelDocument $document, string $orderNumber): Response
    {
        $fileName = 1 === preg_match(SubmittedOrder::ORDER_NUMBER_PATTERN, $orderNumber)
            ? \sprintf('polkurier-label-%s.pdf', $orderNumber)
            : 'polkurier-label.pdf';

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

    /** Id of the signed-in admin user for the audit row of the call; null when the user has none. */
    private function adminId(): ?int
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (null === $user || !method_exists($user, 'getId')) {
            return null;
        }
        $id = $user->getId();

        return \is_int($id) ? $id : null;
    }
}
