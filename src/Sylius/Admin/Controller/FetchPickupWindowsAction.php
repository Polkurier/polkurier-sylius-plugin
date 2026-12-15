<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Pickup\FetchPickupWindows;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\PickupWindowsPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Admin action "fetch pickup windows" on a shipment draft (ADR-0011 P10).
 *
 * POST only, with a CSRF token bound to the shipment id, and only for administrators (checked by
 * ShipmentDraftAccess before the shipment is loaded). Asks the FetchPickupWindows use case for the
 * courier pickup days of the draft, which caches them for the choice form, and redirects back to the
 * draft page (post/redirect/get) with a flash. Submitted form data other than the token is never read. The session
 * is released just before the API call, so the lock is not held for the whole call (ADR-0019 PERF-07).
 *
 * @internal
 */
final class FetchPickupWindowsAction
{
    public const CSRF_TOKEN_PREFIX = CsrfTokenIds::PICKUP_WINDOWS_PREFIX;

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftProvider $drafts,
        private readonly FetchPickupWindows $fetch,
        private readonly PickupWindowsPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX);
        $channelCode = $this->access->channelCodeOf($shipment);

        $draft = $this->drafts->forShipment($shipment);
        // Only the exact value "1" asks again past the cache (the "fetch again" button); anything else is a normal fetch.
        $refresh = '1' === $request->request->get('refresh');
        $this->sessionRelease->release();
        $result = $this->presenter->present(($this->fetch)($draft, $channelCode, $refresh), $draft->pickupRules);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
