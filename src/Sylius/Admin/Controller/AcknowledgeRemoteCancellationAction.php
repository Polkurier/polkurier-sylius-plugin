<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Cancellation\AcknowledgeRemoteCancellation;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\AcknowledgeRemoteCancellationPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "acknowledge the cancellation reported by Polkurier" (R8 S7, ADR-0016 Q2): moves a created order
 * whose last read status is `A` to history and returns the shipment to its draft.
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it sees a
 * submitted shipment, because the use case decides whether the order is remotely cancelled. Reads the
 * external_order_id the admin looked at, rendered by the status card. Flashes the outcome and redirects to the
 * draft page (post/redirect/get). It never calls the Polkurier API.
 *
 * @internal
 */
final class AcknowledgeRemoteCancellationAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_remote_cancel_ack_';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly AcknowledgeRemoteCancellation $acknowledge,
        private readonly AcknowledgeRemoteCancellationPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        $report = ($this->acknowledge)($id, (string) $request->request->get('external_order_id'), $this->adminId());
        $result = $this->presenter->present($report);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /** Id of the signed-in admin user for the resolve row's audit trail (D17); null when the user has none. */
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
