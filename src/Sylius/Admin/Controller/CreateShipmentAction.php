<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\AutoShip\ApplyShipRule;
use Polkurier\SyliusPlugin\Application\Draft\ShipmentDraft;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipment;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentConfirmation;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentOutcome;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentRefusal;
use Polkurier\SyliusPlugin\Application\Submission\CreateShipmentReport;
use Polkurier\SyliusPlugin\Application\Tracking\SyncShipmentTracking;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AutoShipPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\CreateShipmentPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\TrackingSyncPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminActor;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "create order in Polkurier" on a shipment draft (R6, ADR-0013, decision D13).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess). It
 * is the one action that may see a shipment already submitted, because the use case refuses it with a
 * reason of its own. Reads three fields besides the token into a CreateShipmentConfirmation: the
 * fingerprint of the request the admin confirmed, the target key of the transport and account shown
 * (ConfirmationTarget, SEC-2) and the shipped acknowledgement; the draft itself is rebuilt from the order,
 * never from the form. Runs the
 * CreateShipment use case once; for a recorded order it then saves the waybill in Sylius
 * (SyncShipmentTracking, R6 S4) and adds a second flash only if that needs attention. Flashes the outcome
 * and redirects to the draft page, which shows the submitted view for a created or unknown order
 * (post/redirect/get). Closes the session before the API call so a slow call does not block the admin's other requests (ADR-0019 PERF-07); a refusal, which never calls the API, keeps the session open; the flash reopens it.
 *
 * Last, it applies the channel's order state rule (ApplyShipRule::forShipment, ADR-0034 M7) and adds a flash only when
 * the Sylius shipment was marked as shipped, was busy or failed (AutoShipPresenter).
 *
 * @internal
 */
final class CreateShipmentAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::SHIPMENT_CREATE_PREFIX;

    /** Seconds the request may run: the SDK executor allows 55 s (ADR-0013 risk), a killed process would leave `submitting`. */
    private const TIME_LIMIT_SECONDS = 120;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly CreateShipment $create,
        private readonly CreateShipmentPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly SyncShipmentTracking $syncTracking,
        private readonly TrackingSyncPresenter $trackingPresenter,
        private readonly LiveSessionRelease $sessionRelease,
        private readonly ApplyShipRule $autoShip,
        private readonly AutoShipPresenter $autoShipPresenter,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);
        $channelCode = $this->access->channelCodeOf($shipment);

        ExecutionTimeLimit::ensureAtLeast(self::TIME_LIMIT_SECONDS);

        $draft = $this->drafts->forShipment($shipment);
        // The button is hidden for a closed draft, but a crafted POST must not create an order for a cancelled one (ADR-0014 D1),
        // nor for a shipment already marked as shipped without the admin's acknowledgement (D2).
        $eligibility = ShipmentDraftPageRenderer::eligibility($shipment);
        $report = match (true) {
            !$eligibility->isOpen() => CreateShipmentReport::refused(CreateShipmentRefusal::NotEditable, CorrelationId::generate()),
            $eligibility->isWarned() && '1' !== $request->request->get('shipped_acknowledged') => CreateShipmentReport::refused(CreateShipmentRefusal::ShippedNotAcknowledged, CorrelationId::generate()),
            default => $this->createReleasingSession($draft, $channelCode, $request),
        };
        $result = $this->presenter->present($report, $draft->request);

        // The waybill goes into Sylius only after the record is safely `created` (F1, F5); a failure there never undoes the order.
        $attention = (CreateShipmentOutcome::Created === $report->outcome && !$report->unsaved)
            ? $this->trackingPresenter->attention(($this->syncTracking)($id))
            : null;

        // The channel's order state rule (ADR-0034 M7) runs last, outside the order's lock and transaction; it never undoes the order.
        $autoShipped = (CreateShipmentOutcome::Created === $report->outcome && !$report->unsaved)
            ? $this->autoShipPresenter->attention($this->autoShip->forShipment($id))
            : null;

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);

            if (null !== $attention) {
                $session->getFlashBag()->add($attention->type, $attention->message);
            }

            if (null !== $autoShipped) {
                $session->getFlashBag()->add($autoShipped->type, $autoShipped->message);
            }
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /** The only path that calls the API: closes the session first, nothing touches it until the use case returns. */
    private function createReleasingSession(ShipmentDraft $draft, string $channelCode, Request $request): CreateShipmentReport
    {
        $this->sessionRelease->release();

        return ($this->create)($draft, $channelCode, $this->confirmation($request), AdminActor::idFrom($this->tokenStorage));
    }

    /** Posted inputs of the confirmation form; a missing value becomes an empty string, which never matches. */
    private function confirmation(Request $request): CreateShipmentConfirmation
    {
        return new CreateShipmentConfirmation(
            (string) $request->request->get('fingerprint'),
            (string) $request->request->get('target'),
            '1' === $request->request->get('shipped_acknowledged'),
            '1' === $request->request->get('no_cod_acknowledged'),
            (string) $request->request->get('additional_orders_key'),
        );
    }
}
