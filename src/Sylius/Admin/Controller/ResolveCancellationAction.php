<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Cancellation\CancellationChoice;
use Polkurier\SyliusPlugin\Application\Cancellation\ResolveCancellation;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ResolveCancellationPresenter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "resolve the unknown cancellation on my declaration" (R6b, ADR-0013, decision G7).
 *
 * POST only, administrators only, with a CSRF token bound to the shipment id (ShipmentDraftAccess); it sees a
 * submitted shipment, because the use case decides whether it has an unknown cancellation. Reads three fields
 * besides the token, all rendered by the confirmation page: the external_order_id the admin looked at, the
 * `resolution` radio ("cancelled" or "still_active") and the acknowledgement of having checked the Polkurier
 * panel. A missing or unknown resolution is refused here with a flash, before the use case runs. Flashes the
 * outcome and redirects to the draft page (post/redirect/get). It never calls the Polkurier API.
 *
 * @internal
 */
final class ResolveCancellationAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_shipment_cancel_resolve_';

    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ResolveCancellation $resolve,
        private readonly ResolveCancellationPresenter $presenter,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param int $id Sylius shipment id
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $this->access->shipmentForPost($request, $id, self::CSRF_TOKEN_PREFIX, allowSubmitted: true);

        $choice = CancellationChoice::tryFrom((string) $request->request->get('resolution'));
        if (null === $choice) {
            $this->flash($request, 'error', $this->translator->trans('polkurier_sylius.shipment_cancel_resolve.refused.invalid_choice', [], 'flashes'));
        } else {
            $report = ($this->resolve)(
                $id,
                (string) $request->request->get('external_order_id'),
                $choice,
                '1' === (string) $request->request->get('acknowledged'),
                $this->adminId(),
            );
            $result = $this->presenter->present($report);
            $this->flash($request, $result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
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
