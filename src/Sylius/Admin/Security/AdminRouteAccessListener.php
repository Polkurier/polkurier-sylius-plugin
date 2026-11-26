<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Security;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Requires ROLE_ADMINISTRATION_ACCESS on every admin route of the plugin, whatever firewall serves it (SEC-5).
 *
 * The resource CRUD routes (`polkurier_sylius_admin_*`, type sylius.resource) and the live components behind
 * them are otherwise protected only by the admin firewall pattern and its access_control rule. An integrator
 * who imports the routes under another prefix or narrows the firewall would leave the credentials forms open
 * to anonymous users. This listener sits on kernel.request in the Sylius adapter layer, runs after the router
 * (priority 32, so `_route` is known) and after the firewall (priority 8, so the token is loaded), and asks the
 * authorization checker for the role. Without a token or firewall the checker denies, so the request is refused
 * and never reaches the controller. Collaborates with Symfony Security's AuthorizationCheckerInterface only.
 *
 * @internal
 */
final class AdminRouteAccessListener
{
    /** Name prefix shared by every admin route the plugin registers. */
    public const ROUTE_PREFIX = 'polkurier_sylius_admin_';

    /** Role every Sylius administrator holds; the same one the custom admin actions check themselves. */
    public const REQUIRED_ROLE = 'ROLE_ADMINISTRATION_ACCESS';

    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    /**
     * Denies a request (main or sub-request, which carries the parent's route) to a plugin admin route when the current user lacks the administration role.
     *
     * @throws AccessDeniedException when the route belongs to the plugin and the role is not granted; inside a
     *                               firewall this sends an anonymous user to the login page, otherwise it yields 403
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        if (!is_string($route) || !str_starts_with($route, self::ROUTE_PREFIX)) {
            return;
        }

        if (!$this->authorizationChecker->isGranted(self::REQUIRED_ROLE)) {
            throw new AccessDeniedException();
        }
    }
}
