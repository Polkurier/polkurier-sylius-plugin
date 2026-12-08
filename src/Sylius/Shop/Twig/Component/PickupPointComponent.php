<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Twig\Component;

use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\CartPickupPointSelector;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointActionOutcome;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PickupPointRequirement;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\PointsMapAssets;
use Polkurier\SyliusPlugin\Sylius\Shop\Checkout\ShipmentPointCheck;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Order\Context\CartNotFoundException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Pickup point block of one shipment in the shipping step of the checkout (ADR-0009, decision 5).
 *
 * Rendered below the method choices of the shipment with one section per point method offered for it:
 * the shop's shipping form is not re-rendered when the customer picks another method, so the plugin's
 * checkout script shows the section of the checked method only (without the script every section stays
 * visible under its method name). Each section shows the stored point and why it does not satisfy its
 * method yet, from the database only. Both actions check their own CSRF token and go through
 * CartPickupPointSelector, which takes the cart from the cart context; the browser contributes the
 * method code and the point id only:
 *
 * - openMap() asks for a map token and hands it to the checkout script in the browser event MAP_EVENT,
 *   so the token reaches the customer only in the response of that POST, never in the page HTML;
 * - selectPoint() stores the point the customer confirmed on the map.
 *
 * With the `mock` transport the sections list the simulated points instead of the map widget.
 *
 * Both actions close the customer's session once the CSRF token, the method and the cart are checked and before
 * the API is called (LiveSessionRelease, PERF-01): PHP sessions are locked for the whole request, so otherwise
 * the customer's other requests (page loads, cart, checkout steps) would wait up to the API timeout.
 *
 * @internal
 */
#[AsLiveComponent]
final class PickupPointComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    public const CSRF_TOKEN_PREFIX = 'polkurier_pickup_point_';

    /** Browser event (bubbling from the block) asking the checkout script to open the map widget. */
    public const MAP_EVENT = 'polkurier:pickup-point:map';

    /** Shipment of the customer's cart; checked against the cart on every request. */
    #[LiveProp]
    public ?int $shipmentId = null;

    /**
     * Point methods offered for the shipment, with the id of their radio button in the shipping form.
     *
     * @var list<array{code: string, name: string, inputId: string}>
     */
    #[LiveProp]
    public array $methods = [];

    /** Outcome of the action run in this request; not a prop, so it is gone after the next render. */
    public ?PickupPointActionOutcome $outcome = null;

    /** Method whose section ran the action of this request. */
    public ?string $outcomeMethod = null;

    /** @var array<string, ShipmentPointCheck>|null */
    private ?array $checks = null;

    public function __construct(
        private readonly CartContextInterface $cartContext,
        private readonly PickupPointRequirement $requirement,
        private readonly CartPickupPointSelector $selector,
        private readonly CsrfTokenManagerInterface $csrfTokens,
        private readonly PointsMapAssets $mapAssets,
        private readonly LiveSessionRelease $session,
        private readonly ?SimulatedPickupPointCatalog $simulatedPoints = null,
    ) {
    }

    /**
     * Prepares the points map for a method: on success the browser receives MAP_EVENT with the token,
     * the widget files of the token's environment, the provider and the country to centre on; any other
     * outcome is shown in the section of the method.
     *
     * @param string $methodCode point method whose section sent the action; must be one of the block's methods
     * @param string $token      CSRF token issued for this shipment
     *
     * @throws AccessDeniedHttpException for an invalid CSRF token
     */
    #[LiveAction]
    public function openMap(#[LiveArg] string $methodCode, #[LiveArg] string $token): void
    {
        $cart = $this->startAction($methodCode, $token);
        if (null === $cart || null === $this->shipmentId) {
            return;
        }

        $opening = $this->selector->openMap($cart, $this->shipmentId, $methodCode);
        if (PickupPointActionOutcome::MapReady !== $opening->outcome || null === $opening->token || null === $opening->environment) {
            $this->outcome = PickupPointActionOutcome::MapReady === $opening->outcome ? PickupPointActionOutcome::Unavailable : $opening->outcome;

            return;
        }

        $this->dispatchBrowserEvent(self::MAP_EVENT, [
            'methodCode' => $methodCode,
            'token' => $opening->token->getToken(),
            'provider' => $opening->provider,
            'country' => $opening->countryCode,
            ...$this->mapAssets->forEnvironment($opening->environment),
        ]);
    }

    /**
     * Chooses a pickup point for the shipment; the outcome is shown in the section of the method.
     *
     * @param string $methodCode point method whose section sent the action; must be one of the block's methods
     * @param string $pointId    point id from the map widget or the simulated list (untrusted)
     * @param string $token      CSRF token issued for this shipment
     *
     * @throws AccessDeniedHttpException for an invalid CSRF token
     */
    #[LiveAction]
    public function selectPoint(#[LiveArg] string $methodCode, #[LiveArg] string $pointId, #[LiveArg] string $token): void
    {
        $cart = $this->startAction($methodCode, $token);
        if (null === $cart || null === $this->shipmentId) {
            return;
        }

        $this->outcome = $this->selector->select($cart, $this->shipmentId, $methodCode, $pointId)->outcome;
        $this->checks = null;
    }

    /**
     * State of the shipment's point for each point method of the block; empty when the shipment is
     * not part of the customer's cart, in which case the block renders nothing.
     *
     * @return array<string, ShipmentPointCheck> by method code
     */
    public function getChecks(): array
    {
        if (null === $this->checks) {
            $cart = $this->cart();
            $shipment = null === $cart ? null : $this->shipment($cart);
            $this->checks = null === $cart || null === $shipment ? [] : $this->requirement->checkShipment($cart, $shipment, $this->methodCodes());
        }

        return $this->checks;
    }

    /**
     * Fictitious points offered instead of the map with the `mock` transport.
     *
     * @param string|null $provider map widget provider of a section's method
     *
     * @return list<PickupPoint> empty with the `http` transport or for a method without a known provider
     */
    public function simulatedPointsFor(?string $provider): array
    {
        return null === $provider || null === $this->simulatedPoints ? [] : $this->simulatedPoints->simulatedPoints($provider);
    }

    public function getCsrfTokenId(): string
    {
        return self::CSRF_TOKEN_PREFIX . (int) $this->shipmentId;
    }

    /** @return list<string> */
    private function methodCodes(): array
    {
        return array_values(array_map(static fn (array $method): string => $method['code'], $this->methods));
    }

    /**
     * Common start of both actions: the CSRF check, the method of the block and the customer's cart.
     * On success the session is released, so the caller's API call does not hold its lock. This is safe because
     * the shop writes no flash message here, SessionCartSubscriber rewrites the same cart id on kernel.response
     * (which reopens the session) and the point is stored under database pessimistic locks. Early exits keep it open.
     *
     * @return OrderInterface|null the cart, or null when the action ends here with its outcome set
     *
     * @throws AccessDeniedHttpException for an invalid CSRF token
     */
    private function startAction(string $methodCode, string $token): ?OrderInterface
    {
        $this->assertToken($token);
        $this->outcomeMethod = $methodCode;

        if (!in_array($methodCode, $this->methodCodes(), true)) {
            $this->outcome = PickupPointActionOutcome::NotPointMethod;

            return null;
        }

        $cart = $this->cart();
        if (null === $cart || null === $this->shipmentId) {
            $this->outcome = PickupPointActionOutcome::NotChangeable;

            return null;
        }

        $this->session->release();

        return $cart;
    }

    private function assertToken(string $token): void
    {
        if (!$this->csrfTokens->isTokenValid(new CsrfToken($this->getCsrfTokenId(), $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function cart(): ?OrderInterface
    {
        try {
            $cart = $this->cartContext->getCart();
        } catch (CartNotFoundException) {
            return null;
        }

        return $cart instanceof OrderInterface && null !== $cart->getId() && OrderInterface::STATE_CART === $cart->getState() ? $cart : null;
    }

    private function shipment(OrderInterface $cart): ?ShipmentInterface
    {
        foreach ($cart->getShipments() as $shipment) {
            if (null !== $this->shipmentId && $shipment->getId() === $this->shipmentId) {
                return $shipment;
            }
        }

        return null;
    }
}
