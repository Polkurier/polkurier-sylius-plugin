<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Draft;

use Polkurier\SyliusPlugin\Application\Draft\DraftEligibility;
use Polkurier\SyliusPlugin\Application\Draft\DraftServiceChoice;
use Polkurier\SyliusPlugin\Application\Draft\OfferedDraftServices;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Pickup\AvailablePickupWindows;
use Polkurier\SyliusPlugin\Application\Port\ShipmentCancellationStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Status\StatusSyncHealthCheck;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\AcknowledgeRemoteCancellationAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChangeRecipientPointAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ChoosePickupWindowAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\CompareDraftServicesAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\FetchPickupWindowsAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\QuoteShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RefreshShipmentStatusAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\ResetShipmentDraftAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Controller\RestoreDraftSectionAction;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\Model\ShipmentDraftFormData;
use Polkurier\SyliusPlugin\Sylius\Admin\Form\ShipmentDraftType;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ServiceComparisonView;
use Polkurier\SyliusPlugin\Sylius\Admin\Submission\ShipmentSubmissionView;
use Psr\Clock\ClockInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Renders the "Polkurier shipment draft" page for the page action (GET) and the update action (invalid
 * POST), so both produce the same view (ADR-0011, decisions 5 and 8).
 *
 * Builds the draft through ShipmentDraftProvider, creates the edit form from it unless the caller
 * passes a submitted one, and marks the response private and no-store because the page shows
 * recipient data. The edit form and the reset button are offered only while the draft may be edited
 * (decision 11: order new, shipment ready); with the form the page gets the order values of the recipient fields a
 * fresh stored override changes, for the "On the order: …" hints (ADR-0014 W3-D11, no query). The courier pickup section gets the pickup windows from the
 * cache only (AvailablePickupWindows), and only while the draft is editable: rendering the page never
 * calls the Polkurier API (P10); when no windows are cached it tells the pickup live card to fetch them once by
 * itself after the page loads (`pickup_auto_fetch`, ADR-0014 W7a).
 *
 * Once an order was sent (R6) the same page URL shows the submitted view instead: the shipment's row in
 * ShipmentSubmissionStore wins over any draft, and the draft form is not built at all. A row that exists but cannot be read renders the read-only
 * blocked page (E10). An unknown order, and an order whose cancellation is unknown (R6b), also get the last get_orders check; every
 * submitted page gets the CSRF ids of the reconcile, tracking and cancel forms. The draft page lists the shipment's cancelled
 * orders (one extra query, only there).
 *
 * @internal
 */
final class ShipmentDraftPageRenderer
{
    /** Same value as ReconcileShipmentAction::CSRF_TOKEN_PREFIX (that action is written in parallel with this page). */
    private const RECONCILE_CSRF_PREFIX = 'polkurier_shipment_reconcile_';

    /** Same value as SyncShipmentTrackingAction::CSRF_TOKEN_PREFIX (that action is written in parallel with this page). */
    private const TRACKING_SYNC_CSRF_PREFIX = 'polkurier_shipment_tracking_sync_';

    /** Same value as CancelShipmentAction::CSRF_TOKEN_PREFIX (that action is written in parallel with this page). */
    private const CANCEL_CSRF_PREFIX = 'polkurier_shipment_cancel_';

    /** Same value as CheckCancellationAction::CSRF_TOKEN_PREFIX (that action is written in parallel with this page). */
    private const CANCEL_CHECK_CSRF_PREFIX = 'polkurier_shipment_cancel_check_';

    /** Same value as ResolveCancellationAction::CSRF_TOKEN_PREFIX (that action is written in parallel with this page). */
    private const CANCEL_RESOLVE_CSRF_PREFIX = 'polkurier_shipment_cancel_resolve_';

    /** Same value as DownloadShipmentLabelAction::CSRF_TOKEN_PREFIX. */
    private const LABEL_CSRF_PREFIX = 'polkurier_shipment_label_';

    public function __construct(
        private readonly ShipmentDraftProvider $drafts,
        private readonly FormFactoryInterface $forms,
        private readonly Environment $twig,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ClockInterface $clock,
        private readonly ?AvailablePickupWindows $pickupWindows = null,
        private readonly bool $createEnabled = false,
        private readonly ?ShipmentCancellationStore $cancellations = null,
        private readonly ?OfferedDraftServices $offeredServices = null,
        private readonly ?StatusSyncHealthCheck $statusSyncHealth = null,
    ) {
    }

    /**
     * Options of the draft edit form (ShipmentDraftType) of a draft, shared by the page (GET) and the save
     * (UpdateShipmentDraftAction), so the form is built and validated against the same lists. The service choices
     * (ADR-0014 W6-D5) come from the active account's stored carrier list only; without OfferedDraftServices only the
     * draft's own services are offered. No API call.
     *
     * @param ShipmentDraft $draft       the draft the form edits
     * @param string        $channelCode channel of the order
     *
     * @return array<string, mixed>
     */
    public function formOptions(ShipmentDraft $draft, string $channelCode): array
    {
        return [
            'channel_code' => $channelCode,
            'shipment_id' => $draft->shipmentId,
            'offered_services' => $draft->offeredServices(),
            'additional_fields' => $draft->serviceOptions->getFields(),
            'service_choices' => $this->serviceChoices($draft, $channelCode),
            'service_placeholder' => '' === $draft->request->getServiceCode(),
        ];
    }

    /**
     * @param ShipmentInterface  $shipment shipment of an order, as loaded by ShipmentDraftAccess
     * @param FormInterface|null $form     submitted form to show with its errors; null creates a fresh one
     * @param int                $status   HTTP status of the response (422 for an invalid submission)
     * @param bool               $parcelRowsChanged true when the form is shown after an add / remove parcel row button
     *                                              (ADR-0014 W5-D1): the template says the list is not saved yet
     * @param ServiceComparisonView|null $comparison result of the "compare prices" action (ADR-0014 W6c), shown in the
     *                                              service card as `service_comparison`; only an editable draft page shows it
     * @param int|null           $focusParcelRow after a parcel row change: index of the added row, whose first field gets the
     *                                              focus; null focuses the "Add parcel" button (after a remove) or nothing
     *                                              when it is not shown (row limit reached; ADR-0014 W7d)
     */
    public function render(ShipmentInterface $shipment, ?FormInterface $form = null, int $status = Response::HTTP_OK, bool $parcelRowsChanged = false, ?ServiceComparisonView $comparison = null, ?int $focusParcelRow = null): Response
    {
        $order = $shipment->getOrder();
        $shipmentId = $shipment->getId();
        $lookup = is_int($shipmentId) ? $this->submissions->lookup($shipmentId) : null;
        if (true === $lookup?->blocked) {
            return $this->privateResponse($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_submission/blocked.html.twig', [
                'shipment' => $shipment,
                'order' => $order,
            ]), $status);
        }
        $record = $lookup?->record;
        if (null !== $record) {
            $now = $this->clock->now();
            $effective = $record->effectiveState($now);
            $checked = ShipmentRecord::STATE_UNKNOWN === $effective || ShipmentRecord::STATE_CANCEL_UNKNOWN === $effective;

            return $this->privateResponse($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_submission/show.html.twig', [
                'shipment' => $shipment,
                'order' => $order,
                'view' => ShipmentSubmissionView::of(
                    $record,
                    $this->submissions->attemptsOf($record->shipmentId, 20),
                    $now,
                    $checked ? $this->submissions->lastAttempt($record->shipmentId, $record->externalOrderId, AttemptOperation::GetOrders) : null,
                ),
                'reconcile_csrf_token_id' => self::RECONCILE_CSRF_PREFIX . $record->shipmentId,
                'sylius_tracking' => $shipment->getTracking(),
                'tracking_sync_csrf_token_id' => self::TRACKING_SYNC_CSRF_PREFIX . $record->shipmentId,
                'cancel_csrf_token_id' => self::CANCEL_CSRF_PREFIX . $record->shipmentId,
                'cancel_check_csrf_token_id' => self::CANCEL_CHECK_CSRF_PREFIX . $record->shipmentId,
                'cancel_resolve_csrf_token_id' => self::CANCEL_RESOLVE_CSRF_PREFIX . $record->shipmentId,
                'label_csrf_token_id' => self::LABEL_CSRF_PREFIX . $record->shipmentId,
                'status_refresh_csrf_token_id' => RefreshShipmentStatusAction::CSRF_TOKEN_PREFIX . $record->shipmentId,
                'remote_cancel_ack_csrf_token_id' => AcknowledgeRemoteCancellationAction::CSRF_TOKEN_PREFIX . $record->shipmentId,
                // R8 S6: one indexed read, only while the order is still checked automatically.
                'status_sync_health' => ShipmentRecord::STATE_CREATED === $effective && null !== $record->status->nextCheckAt
                    ? $this->statusSyncHealth?->check($record->simulated) : null,
            ]), $status);
        }

        $draft = $this->drafts->forShipment($shipment);
        $editable = self::isEditable($shipment);
        $channelCode = $order?->getChannel()?->getCode();

        $context = [
            'shipment' => $shipment,
            'order' => $order,
            'draft' => $draft,
            'quote_csrf_token_id' => QuoteShipmentDraftAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
            'compare_csrf_token_id' => CompareDraftServicesAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
            'service_comparison' => $editable ? $comparison : null,
            'reset_csrf_token_id' => ResetShipmentDraftAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
            'restore_section_csrf_token_id' => RestoreDraftSectionAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
            'editable' => $editable,
            'parcel_rows_changed' => $parcelRowsChanged,
            'parcel_focus_row' => $parcelRowsChanged ? $focusParcelRow : null,
            'cancelled_orders' => null !== $this->cancellations && is_int($shipmentId) ? $this->cancellations->cancelledOrdersOf($shipmentId) : [],
            'create_enabled' => $this->createEnabled,
            'pickup_windows_csrf_token_id' => FetchPickupWindowsAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
            'pickup_choice_csrf_token_id' => ChoosePickupWindowAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
            'recipient_point_csrf_token_id' => ChangeRecipientPointAction::CSRF_TOKEN_PREFIX . $draft->shipmentId,
        ];
        // Windows are offered only on an editable draft, so a locked one costs no settings queries. The page reads the
        // cache only; the pickup live card fetches by itself when told so (ADR-0014 W7a).
        $availability = $editable && null !== $channelCode && ($draft->pickupRules->needsPickup() || !$draft->pickupRules->reported)
            ? $this->pickupWindows?->availabilityFor($draft, $channelCode)
            : null;
        $context['pickup_windows'] = $availability?->windows;
        $context['pickup_auto_fetch'] = $availability?->autoFetch ?? false;
        if ($editable) {
            if (null === $form) {
                // A fresh form carries the basis of the values it is prefilled with (G1); a re-rendered submitted form keeps its own.
                $data = ShipmentDraftFormData::fromDraft($draft);
                $data->basis = $this->drafts->formBasisFor($shipment)->toToken();
                $form = $this->forms->create(ShipmentDraftType::class, $data, $this->formOptions($draft, $channelCode ?? ''));
            }
            $context['form'] = $form->createView();
            $context['recipient_order_values'] = self::recipientOrderValues($draft);
        }

        return $this->privateResponse($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_draft/show.html.twig', $context), $status);
    }

    /**
     * The order values of the recipient fields the admin changed, for the "On the order: …" hints under the edit
     * fields (ADR-0014 W3-D11). Only a stored override the draft applies counts: a stale one (the order recipient
     * changed since, reported as `recipient: stale_override`) is ignored by the draft, so its fields show the order
     * values already and get no hint. Built from the draft in memory: no query.
     *
     * @param ShipmentDraft $draft the draft the page shows
     *
     * @return array<string, string> form field name (person, company, street, postcode, city, phone, email) => the
     *                               order value, '—' when the order has none; the street hint is the joined street
     *                               and stands for the house and flat number too; [] without a fresh override
     */
    public static function recipientOrderValues(ShipmentDraft $draft): array
    {
        $override = $draft->stored?->overrides->recipient;
        $order = $draft->orderRecipient;
        if (null === $override || null === $order || $override->isEmpty()) {
            return [];
        }
        foreach ($draft->report->forPath('recipient') as $problem) {
            if (Problem::STALE_OVERRIDE === $problem->code) {
                return [];
            }
        }

        $values = array_filter([
            'person' => null !== $override->person ? $order->getPerson() : null,
            'company' => null !== $override->company ? $order->getCompany() : null,
            // A confirmed uncertain split (W3-D10) stores the order split itself: no different order value to show.
            'street' => null !== $override->street && !$override->street->equals($order->getAddress()) ? $order->getAddress()->joined() : null,
            'postcode' => null !== $override->postcode ? $order->getPostcode() : null,
            'city' => null !== $override->city ? $order->getCity() : null,
            'phone' => null !== $override->phone ? $order->getPhone() : null,
            'email' => null !== $override->email ? $order->getEmail() : null,
        ], static fn (?string $value): bool => null !== $value);

        return array_map(static fn (string $value): string => '' === trim($value) ? '—' : $value, $values);
    }

    /**
     * @return array<string, DraftServiceChoice>
     */
    private function serviceChoices(ShipmentDraft $draft, string $channelCode): array
    {
        if (null !== $this->offeredServices) {
            return $this->offeredServices->forDraft($channelCode, $draft);
        }

        $choices = [];
        $effective = $draft->request->getServiceCode();
        if ('' !== $effective) {
            $choices[$effective] = new DraftServiceChoice($effective, $draft->serviceName ?? $effective, $draft->pointService, true, $effective === $draft->defaultServiceCode);
        }
        $default = $draft->defaultServiceCode;
        if (null !== $default && !isset($choices[$default])) {
            $choices[$default] = new DraftServiceChoice($default, $draft->defaultServiceName ?? $default, true === $draft->defaultPointService, true, true);
        }

        return $choices;
    }

    private function privateResponse(string $html, int $status): Response
    {
        $response = new Response($html, $status);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Eligibility of the shipment by its Sylius order and shipment states (ADR-0014 D1); whether a Polkurier
     * order already exists is checked separately, through the submission store.
     */
    public static function eligibility(ShipmentInterface $shipment): DraftEligibility
    {
        return DraftEligibility::of($shipment->getOrder()?->getState(), $shipment->getState());
    }

    /** Whether the Sylius states allow editing the draft and creating the order (ADR-0014 D1; a shipped shipment is editable with a warning). */
    public static function isEditable(ShipmentInterface $shipment): bool
    {
        return self::eligibility($shipment)->isOpen();
    }
}
