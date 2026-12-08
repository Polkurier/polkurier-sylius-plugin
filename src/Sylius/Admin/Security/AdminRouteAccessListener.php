<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Security;

use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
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
 * The admin live components are guarded as well (comprehensive audit SEC-04): they are served by the generic
 * route `sylius_admin_live_component` (or `ux_live_component`), so the route name alone says nothing about them.
 * The router also stores the component name in the `_live_component` attribute; every plugin admin component key
 * starts with COMPONENT_PREFIX, and that is checked whatever route serves the request. Batch sub-requests
 * (BatchActionController) carry the service id instead of the name; they are covered because the main `_batch`
 * request already passed this check. The shop component `polkurier_sylius_shop:` is intentionally outside: it
 * must stay public for guests at checkout.
 *
 * @internal
 */
final class AdminRouteAccessListener
{
    /** Name prefix shared by every admin route the plugin registers. */
    public const ROUTE_PREFIX = 'polkurier_sylius_admin_';

    /** Key prefix shared by every admin live component the plugin registers (tag `sylius.live_component.admin`). */
    public const COMPONENT_PREFIX = 'polkurier_sylius_admin:';

    /** Role every Sylius administrator holds; the same one the custom admin actions check themselves. */
    public const REQUIRED_ROLE = 'ROLE_ADMINISTRATION_ACCESS';

    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    /**
     * Denies a request (main or sub-request, which carries the parent's route) to a plugin admin route when the current user lacks the administration role.
     *
     * A plugin admin route is guarded by its name; a plugin admin live component by the `_live_component` name,
     * whatever route serves it. Batch sub-requests carry the service id and were checked on the main request; the
     * shop component `polkurier_sylius_shop:` is intentionally not guarded.
     *
     * @throws AccessDeniedException     when the route belongs to the plugin and the role is not granted; inside a
     *                                   firewall this sends an anonymous user to the login page, otherwise it yields 403
     * @throws AccessDeniedHttpException when an admin live component is requested without the role; a plain 403,
     *                                   because a fetch call from the page must not receive a login redirect
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;

        $route = $attributes->get('_route');
        if (is_string($route) && str_starts_with($route, self::ROUTE_PREFIX) && !$this->authorizationChecker->isGranted(self::REQUIRED_ROLE)) {
            throw new AccessDeniedException();
        }

        $component = $attributes->get('_live_component');
        if (is_string($component) && str_starts_with($component, self::COMPONENT_PREFIX) && !$this->authorizationChecker->isGranted(self::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }
    }
}
