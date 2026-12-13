<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Label\FetchLabelBundle;
use Polkurier\SyliusPlugin\Application\Label\FetchLabelBundleReport;
use Polkurier\SyliusPlugin\Application\Label\LabelBundleItem;
use Polkurier\SyliusPlugin\Application\Label\LabelBundleOutcome;
use Polkurier\SyliusPlugin\Application\Label\LabelBundleRefusal;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkSelectionLoader;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkShipmentsAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\LabelBundlePresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "download the combined label" of one account group on the bulk shipping page (ADR-0028 K14-K16,
 * invariants 5 and 6).
 *
 * POST only, administrators only, CSRF token `polkurier_bulk_labels`. Reads the posted orders (`items[]` =
 * `shipmentId:externalOrderId`); the channel of each is resolved here from the shipment, never posted. A selection
 * over `bulk.max_shipments`, a malformed item or an unknown shipment is refused before anything else; otherwise
 * FetchLabelBundle runs once (one `get_label` call for the whole group, or a refusal of the whole group). A fetched
 * bundle is answered with the PDF from memory with the headers of DownloadShipmentLabelAction; every other outcome
 * flashes a message (LabelBundlePresenter) and redirects (303) back to the bulk page of the posted selection
 * (`ids[]`, `source`). Closes the session before the call (ADR-0019 PERF-07). The file is neither stored nor logged.
 *
 * @internal
 */
final class DownloadLabelBundleAction
{
    /** Seconds the request may run: one get_label call, bounded by the SDK executor (55 s). */
    private const TIME_LIMIT_SECONDS = 120;

    private const ITEM_PATTERN = '/^([1-9]\d{0,18}):([A-Za-z0-9-]{1,64})\z/';

    /**
     * @param int $maxShipments `polkurier_sylius.bulk.max_shipments`
     */
    public function __construct(
        private readonly BulkShipmentsAccess $access,
        private readonly BulkSelectionLoader $loader,
        private readonly FetchLabelBundle $fetchBundle,
        private readonly LabelBundlePresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LiveSessionRelease $sessionRelease,
        private readonly ClockInterface $clock,
        private readonly int $maxShipments,
    ) {
    }

    /**
     * @return Response the PDF attachment, or a 303 redirect to the bulk page with a flash message
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     */
    public function __invoke(Request $request): Response
    {
        $this->access->assertPost($request, BulkShipmentsAccess::LABELS_TOKEN_ID);

        $raw = $request->request->all()['items'] ?? [];
        $raw = \is_array($raw) ? array_values($raw) : [];
        if (\count($raw) > $this->maxShipments) {
            return $this->back($request, FetchLabelBundleReport::refused(LabelBundleRefusal::TooMany, CorrelationId::generate()));
        }

        $parsed = [];
        foreach ($raw as $value) {
            if (!\is_string($value) || 1 !== preg_match(self::ITEM_PATTERN, $value, $match)) {
                return $this->back($request, FetchLabelBundleReport::refused(LabelBundleRefusal::NotEligible, CorrelationId::generate()));
            }
            $parsed[] = [(int) $match[1], $match[2]];
        }
        if ([] === $parsed) {
            return $this->back($request, FetchLabelBundleReport::refused(LabelBundleRefusal::Empty, CorrelationId::generate()));
        }

        $shipments = $this->loader->channelsOf(array_values(array_unique(array_column($parsed, 0))));
        $orderNumbers = array_map(static fn (array $shipment): string => $shipment['order'], $shipments);
        $items = [];
        $unknown = [];
        foreach ($parsed as [$shipmentId, $externalOrderId]) {
            if (!isset($shipments[$shipmentId])) {
                $unknown[$shipmentId] = $shipmentId;

                continue;
            }
            $items[] = new LabelBundleItem($shipmentId, $externalOrderId, $shipments[$shipmentId]['channel']);
        }
        if ([] !== $unknown) {
            return $this->back($request, FetchLabelBundleReport::refused(LabelBundleRefusal::NotEligible, CorrelationId::generate(), array_values($unknown)), $orderNumbers);
        }

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);
        $adminId = AdminActor::idFrom($this->tokenStorage);
        $this->sessionRelease->release();
        $report = ($this->fetchBundle)($items, $adminId);
        if (LabelBundleOutcome::Fetched === $report->outcome && null !== $report->document) {
            return $this->attachment($report->document, $report->orderCount);
        }

        return $this->back($request, $report, $orderNumbers);
    }

    /**
     * The merged PDF as a download, with the headers of DownloadShipmentLabelAction (ADR-0015 Q4): attachment only, no
     * caching, no MIME sniffing and a sandbox policy in case a browser opens it anyway. The name holds no order data.
     */
    private function attachment(LabelDocument $document, int $orderCount): Response
    {
        $fileName = \sprintf('polkurier-labels-%d-%s.pdf', $orderCount, $this->clock->now()->format('Ymd-His'));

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

    /**
     * Flashes the outcome and redirects to the bulk page of the posted selection.
     *
     * @param array<int, string> $orderNumbers Sylius order number per shipment id
     */
    private function back(Request $request, FetchLabelBundleReport $report, array $orderNumbers = []): RedirectResponse
    {
        $result = $this->presenter->present($report, $orderNumbers);
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse(
            $this->urlGenerator->generate('polkurier_sylius_admin_bulk_shipments', [
                'ids' => BulkShipmentsAccess::ids($request->request->all()),
                'source' => BulkShipmentsAccess::source($request->request->all()),
            ]),
            Response::HTTP_SEE_OTHER,
        );
    }
}
