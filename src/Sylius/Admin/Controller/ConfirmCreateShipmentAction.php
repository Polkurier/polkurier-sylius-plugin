<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\ConfirmationTarget;
use Polkurier\SyliusPlugin\Application\Submission\RequestSnapshot;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Admin page "confirm creating the order in Polkurier" (R6, ADR-0013, decision D13).
 *
 * GET only, administrators only. Summarises exactly what will be sent and in which environment, and
 * carries the fingerprint of that request in a form that POSTs to CreateShipmentAction, so a draft that
 * changed in the meantime is refused instead of sent. The form also carries the ConfirmationTarget key of
 * the transport and account shown (SEC-2), so a channel switched to another environment or login before the
 * POST is refused too. It never calls the Polkurier API. A shipment that
 * was already submitted (or whose row is blocked, E10) goes back to the draft page (which shows the submitted view); a switched-off
 * feature or a draft with errors goes back with a flash. The page shows recipient data, so the
 * response is private and no-store.
 *
 * @internal
 */
final class ConfirmCreateShipmentAction
{
    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentDraftProvider $drafts,
        private readonly ApiProfileProvider $profiles,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly bool $enabled,
        private readonly string $transport,
    ) {
    }

    public function __invoke(Request $request, int $id): Response
    {
        $shipment = $this->access->shipment($id);
        if (!$this->submissions->lookup($id)->isDraft()) {
            return $this->redirect($request, $id);
        }

        $channelCode = $shipment->getOrder()?->getChannel()?->getCode();
        if (null === $channelCode) {
            throw new NotFoundHttpException();
        }

        if (!$this->enabled) {
            return $this->redirect($request, $id, 'polkurier_sylius.shipment_create.refused.disabled');
        }
        $eligibility = ShipmentDraftPageRenderer::eligibility($shipment);
        if (!$eligibility->isOpen()) {
            return $this->redirect($request, $id, 'polkurier_sylius.shipment_create.refused.not_editable');
        }

        $draft = $this->drafts->forShipment($shipment);
        if (!$draft->isSendable()) {
            return $this->redirect($request, $id, 'polkurier_sylius.shipment_create.refused.not_sendable');
        }

        try {
            $fingerprint = RequestSnapshot::fingerprint($draft->request);
        } catch (\JsonException) {
            return $this->redirect($request, $id, 'polkurier_sylius.shipment_create.refused.not_sendable');
        }

        $environment = $this->environment($channelCode);
        $simulated = 'mock' === $this->transport;

        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/shipment_draft/confirm_create.html.twig', [
            'shipment' => $shipment,
            'order' => $shipment->getOrder(),
            'draft' => $draft,
            'request' => $draft->request,
            'fingerprint' => $fingerprint,
            'environment' => $environment,
            'target' => $this->target($channelCode, $environment, $simulated),
            'simulated' => $simulated,
            'csrf_token_id' => CreateShipmentAction::CSRF_TOKEN_PREFIX . $id,
            'shipped_acknowledgement' => $eligibility->isWarned(),
            'no_cod_acknowledgement' => $draft->isUnpaidWithoutCod(),
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** Active environment of the channel for the warning banner; null when the channel is not configured. */
    private function environment(string $channelCode): ?ApiEnvironment
    {
        try {
            return $this->profiles->getActiveEnvironment($channelCode);
        } catch (PolkurierApiException) {
            return null;
        }
    }

    /**
     * ConfirmationTarget key of the account the page shows; empty when the profile cannot be resolved, in which
     * case the POST is refused as a configuration failure before the key is compared.
     */
    private function target(string $channelCode, ?ApiEnvironment $environment, bool $simulated): string
    {
        if (null === $environment) {
            return '';
        }

        try {
            return ConfirmationTarget::key($this->profiles->getProfile($channelCode, $environment), $simulated);
        } catch (PolkurierApiException) {
            return '';
        }
    }

    private function redirect(Request $request, int $id, ?string $flashKey = null): RedirectResponse
    {
        $session = $request->getSession();
        if (null !== $flashKey && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $this->translator->trans($flashKey, [], 'flashes'));
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_shipment_draft_show', ['id' => $id]));
    }
}
