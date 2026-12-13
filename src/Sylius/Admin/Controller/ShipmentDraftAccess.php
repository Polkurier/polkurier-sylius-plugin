<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Shared entry check of the admin actions that work on the draft of one Sylius shipment (the draft
 * page and the "quote", "update" and "reset" actions; ADR-0011, decision 8).
 *
 * Checks, in this order: administrator access, for a POST the CSRF token bound to the action and the
 * shipment id (before the shipment is even loaded), then loads the shipment and refuses anything that
 * is not a Core shipment of an order. A POST is also refused (409) once the shipment left the draft
 * state or its row cannot be read (R6, ADR-0013, E10), so no draft-mutating action can touch a shipment that was submitted; only the
 * create action opts out. Submitted form data other than the token is never read.
 *
 * @internal
 */
final class ShipmentDraftAccess
{
    /**
     * @param RepositoryInterface<ShipmentInterface> $shipments the Sylius shipment repository
     */
    public function __construct(
        private readonly RepositoryInterface $shipments,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly ShipmentSubmissionStore $submissions,
    ) {
    }

    /**
     * Shipment for a read-only page.
     *
     * @throws AccessDeniedHttpException when the user is not an administrator
     * @throws NotFoundHttpException     when the shipment does not exist or has no order
     */
    public function shipment(int $id): ShipmentInterface
    {
        $this->assertAdministrator();

        return $this->load($id);
    }

    /**
     * Whether a Polkurier order exists for the shipment, or its row cannot be read; the draft is then no longer editable.
     */
    public function isSubmitted(int $id): bool
    {
        return !$this->submissions->lookup($id)->isDraft();
    }

    /**
     * Shipment for a state-changing request (POST).
     *
     * @param string $tokenPrefix    prefix of the CSRF token id, followed by the shipment id; defaults to the quote action's
     * @param bool   $allowSubmitted true only for the create action, which must see a submitted shipment to refuse it itself
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     * @throws NotFoundHttpException     when the shipment does not exist or has no order
     * @throws ConflictHttpException     when the shipment was already submitted and `$allowSubmitted` is false
     */
    public function shipmentForPost(Request $request, int $id, string $tokenPrefix = QuoteShipmentDraftAction::CSRF_TOKEN_PREFIX, bool $allowSubmitted = false): ShipmentInterface
    {
        return $this->shipmentForToken($id, (string) $request->request->get('_csrf_token'), $tokenPrefix, $allowSubmitted);
    }

    /**
     * Shipment for a state-changing request whose CSRF token does not come as the `_csrf_token` form field, e.g. a
     * live component action (ADR-0010, decision 3; ADR-0014 W7a). Same checks, in the same order, as shipmentForPost().
     *
     * @param string $token          the submitted CSRF token value
     * @param string $tokenPrefix    prefix of the CSRF token id, followed by the shipment id
     * @param bool   $allowSubmitted true only for an action that must see a submitted shipment to refuse it itself
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     * @throws NotFoundHttpException     when the shipment does not exist or has no order
     * @throws ConflictHttpException     when the shipment was already submitted and `$allowSubmitted` is false
     */
    public function shipmentForToken(int $id, string $token, string $tokenPrefix, bool $allowSubmitted = false): ShipmentInterface
    {
        $this->assertAdministrator();

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken($tokenPrefix . $id, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $shipment = $this->load($id);
        if (!$allowSubmitted && !$this->submissions->lookup($id)->isDraft()) {
            throw new ConflictHttpException('The shipment was already submitted to Polkurier or its state is not readable.');
        }

        return $shipment;
    }

    /**
     * Code of the channel the order of the shipment belongs to; the account and settings of an action follow it.
     *
     * @param ShipmentInterface $shipment a shipment loaded by this class
     *
     * @throws NotFoundHttpException when the order of the shipment has no channel
     */
    public function channelCodeOf(ShipmentInterface $shipment): string
    {
        return $shipment->getOrder()?->getChannel()?->getCode() ?? throw new NotFoundHttpException();
    }

    private function assertAdministrator(): void
    {
        if (!$this->authorizationChecker->isGranted(AdminRouteAccessListener::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }
    }

    private function load(int $id): ShipmentInterface
    {
        $shipment = $this->shipments->find($id);
        if (!$shipment instanceof ShipmentInterface || null === $shipment->getOrder()) {
            throw new NotFoundHttpException();
        }

        return $shipment;
    }
}
