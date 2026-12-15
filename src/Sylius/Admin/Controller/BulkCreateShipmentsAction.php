<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Bulk\BulkCreateItem;
use Polkurier\SyliusPlugin\Application\Bulk\BulkCreateShipments;
use Polkurier\SyliusPlugin\Application\Bulk\BulkRowOutcome;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkResultsMemory;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReview;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReviewBuilder;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkRunResultRow;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkSelection;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkSelectionLoader;
use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkShipmentsAccess;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\DetachedOrdersProvider;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "send selected" of the bulk shipping page (ADR-0028 K4, K10, K12, invariants 2 and 3).
 *
 * POST only, administrators only, CSRF token `polkurier_bulk_create`. Reloads the selection from the posted `ids[]`
 * (never trusting posted channels or states), rebuilds the review and takes only the ticked shipments (`selected[]`)
 * that are part of it and selectable; any other ticked id is reported as not selectable and never sent. Each taken row
 * becomes a BulkCreateItem with the fingerprint and account key the page showed (`fingerprint[<id>]`, `target[<id>]`,
 * compared again inside CreateShipment) and a lazy draft factory that rebuilds the draft from the order and the saved
 * edits right before the row is sent, never from the form. Raises the time limit to the bulk time budget plus the
 * single-call limit, closes the session before the run (ADR-0019 PERF-07), runs BulkCreateShipments once, keeps the
 * results (ids and codes only) in the session and redirects (303) to the page with `run=<token>`.
 *
 * @internal
 */
final class BulkCreateShipmentsAction
{
    /**
     * Seconds the last row may take after the budget. Worst row = 2 x (timeouts.total max 55 s + 2 x 3 s host-guard
     * wait) = 122 s, plus a margin.
     */
    private const LAST_ROW_SECONDS = 150;

    /**
     * @param bool $enabled           `polkurier_sylius.order_submission.enabled`
     * @param int  $timeBudgetSeconds `polkurier_sylius.bulk.time_budget`
     */
    public function __construct(
        private readonly BulkShipmentsAccess $access,
        private readonly BulkSelectionLoader $loader,
        private readonly BulkReviewBuilder $builder,
        private readonly ShipmentDraftProvider $drafts,
        private readonly DetachedOrdersProvider $detachedOrders,
        private readonly BulkCreateShipments $bulkCreate,
        private readonly BulkResultsMemory $memory,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly LiveSessionRelease $sessionRelease,
        private readonly TranslatorInterface $translator,
        private readonly bool $enabled,
        private readonly int $timeBudgetSeconds,
    ) {
    }

    /**
     * @return RedirectResponse 303 to the bulk page, with the run token when a run happened
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $this->access->assertPost($request, BulkShipmentsAccess::CREATE_TOKEN_ID);

        $posted = $request->request->all();
        $selection = $this->loader->load(BulkShipmentsAccess::ids($posted), BulkShipmentsAccess::source($posted));
        if (null !== $selection->refusal || $selection->isLabelsMode()) {
            return $this->back($request, $selection);
        }
        if (!$this->enabled) {
            return $this->back($request, $selection, $this->translator->trans('polkurier_sylius.shipment_create.refused.disabled', [], 'flashes'));
        }

        $selected = BulkSelectionLoader::normalizeIds($posted['selected'] ?? null);
        // Drafts are built only for the ticked rows: the others are never sent, and the rows are rebuilt before sending anyway.
        $review = $this->builder->build($selection->only($selected));
        $fingerprints = \is_array($posted['fingerprint'] ?? null) ? $posted['fingerprint'] : [];
        $targets = \is_array($posted['target'] ?? null) ? $posted['target'] : [];

        [$items, $refused] = $this->items($selection, $review, $selected, $fingerprints, $targets);
        if ([] === $items && [] === $refused) {
            return $this->back($request, $selection, $this->translator->trans('polkurier_sylius.ui.bulk_shipments.flash.nothing_selected'));
        }

        $orderNumbers = [];
        foreach ($selection->shipments as $shipment) {
            $orderNumbers[$shipment->shipmentId] = $shipment->orderNumber;
        }

        ExecutionTimeLimit::ensureAtLeast(max(1, $this->timeBudgetSeconds + self::LAST_ROW_SECONDS));
        $adminId = AdminActor::idFrom($this->tokenStorage);
        $this->sessionRelease->release();
        $report = ($this->bulkCreate)($items, $adminId);
        $token = $this->memory->remember($report, $orderNumbers, $refused);

        return new RedirectResponse(
            $this->urlGenerator->generate('polkurier_sylius_admin_bulk_shipments', $selection->routeParameters() + ['run' => $token]),
            Response::HTTP_SEE_OTHER,
        );
    }

    /**
     * The items to send, in page order, and the ticked ids the page did not offer for creation.
     *
     * @param list<int>    $selected     ticked shipment ids
     * @param array<mixed> $fingerprints posted fingerprint per shipment id
     * @param array<mixed> $targets      posted target key per shipment id
     *
     * @return array{list<BulkCreateItem>, list<BulkRunResultRow>}
     */
    private function items(BulkSelection $selection, BulkReview $review, array $selected, array $fingerprints, array $targets): array
    {
        $ticked = array_flip($selected);
        $items = [];
        $refused = [];
        foreach ($selection->shipments as $shipment) {
            if (!isset($ticked[$shipment->shipmentId])) {
                continue;
            }
            unset($ticked[$shipment->shipmentId]);
            $row = $review->row($shipment->shipmentId);
            if (null === $row || !$row->isSelectable()) {
                $refused[] = new BulkRunResultRow($shipment->shipmentId, $shipment->orderNumber, BulkRowOutcome::Skipped->value, BulkRunResultRow::REFUSAL_NOT_SELECTABLE);

                continue;
            }

            $entity = $shipment->shipment;
            $items[] = new BulkCreateItem(
                $shipment->shipmentId,
                $shipment->channelCode,
                self::posted($fingerprints, $shipment->shipmentId),
                self::posted($targets, $shipment->shipmentId),
                fn (): ShipmentDraft => $this->freshDraft($entity),
                $row->cashOnDelivery,
                $row->summary?->serviceCode ?? '',
            );
        }

        // Ticked ids that are not shipments of the selection: never sent, but reported (bounded by the selection limit).
        foreach (\array_slice(array_keys($ticked), 0, $selection->limit) as $shipmentId) {
            $refused[] = new BulkRunResultRow((int) $shipmentId, '', BulkRowOutcome::Skipped->value, BulkRunResultRow::REFUSAL_NOT_SELECTABLE);
        }

        return [$items, $refused];
    }

    /**
     * Draft of the row, built again from the order and the saved edits just before the row is sent (invariant 2): the
     * per-request memos filled while the review was built are dropped first.
     */
    private function freshDraft(ShipmentInterface $shipment): ShipmentDraft
    {
        $this->drafts->reset();
        $this->detachedOrders->reset();

        return $this->drafts->forShipment($shipment);
    }

    /**
     * A posted string value for a shipment id; anything missing or malformed becomes '', which never matches.
     *
     * @param array<mixed> $values
     */
    private static function posted(array $values, int $shipmentId): string
    {
        $value = $values[$shipmentId] ?? $values[(string) $shipmentId] ?? '';

        return \is_string($value) && 1 === preg_match('/^[0-9a-f]{64}\z/', $value) ? $value : '';
    }

    private function back(Request $request, BulkSelection $selection, ?string $message = null): RedirectResponse
    {
        $session = $request->getSession();
        if (null !== $message && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }

        return new RedirectResponse(
            $this->urlGenerator->generate('polkurier_sylius_admin_bulk_shipments', $selection->routeParameters()),
            Response::HTTP_SEE_OTHER,
        );
    }
}
