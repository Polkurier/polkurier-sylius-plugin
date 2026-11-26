<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Submission\ReleaseShipment;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ReleaseShipmentPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Admin action "release the shipment for a new attempt" on a submission of unknown outcome (R6 S3, ADR-0013).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess). Like
 * CreateShipmentAction it sees an already submitted shipment, because the use case decides whether it
 * may be released. Reads three fields besides the token: the external order id the admin looked at,
 * the acknowledgement of the duplicate risk and, in the declaration path, the declaration that the
 * order does not exist in the Polkurier panel. Runs ReleaseShipment, flashes its outcome and redirects to
 * the draft page (post/redirect/get). It never calls the Polkurier API.
 *
 * @internal
 */
final class ReleaseShipmentAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_release_';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ReleaseShipment $release,
        private readonly ReleaseShipmentPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $shipment = $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        $report = ($this->release)(
            $id,
            (string) $request->request->get('external_order_id'),
            '1' === (string) $request->request->get('acknowledged'),
            '1' === (string) $request->request->get('declared'),
            $this->adminId(),
        );
        $result = $this->presenter->present($report, (string) $shipment->getOrder()?->getNumber());

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    /** Id of the signed-in admin user for the release row's audit trail (D17); null when the user has none. */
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
