<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Shop\Checkout;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\PickupPoint\CheckoutCallRefusedException;
use Polkurier\SyliusPlugin\Application\PickupPoint\MapTokens;
use Polkurier\SyliusPlugin\Application\PickupPoint\PickupPointLookups;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPointNotChangeableException;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ShipmentPickupPointInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ShipmentPickupPointRepositoryInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * The two pickup point actions of the checkout (ADR-0009, decisions 3 to 5, 8, 11 and 14): opening the
 * map and choosing a point for one shipment of the customer's cart.
 *
 * Called by the checkout point component (W4) after its own CSRF check, with the cart taken from the
 * cart context, never with an order id from the request. Every action checks that the order is still
 * a cart, that the shipment belongs to it and that the method sent by the browser is a point method of
 * the cart's channel; the provider comes from the mapping, the point data from the directory, so the
 * browser contributes only the method code and the point id. Each action costs the cart one attempt of
 * its own rate limit before anything else is asked; a call that would reach the API also counts against
 * the client's limit, and reaching it ends in the same "too many attempts" outcome. Failures end in an
 * outcome for the customer; API details stay in the `polkurier` log of the executor.
 *
 * @internal
 */
final class CartPickupPointSelector
{
    /**
     * @param ShipmentPickupPointRepositoryInterface<ShipmentPickupPointInterface> $points
     * @param RateLimiterFactory                                                     $cartLimiter attempts of one cart
     * @param string                                                                 $transport   configured transport name (`mock` or `http`)
     */
    public function __construct(
        private readonly PointMethodResolver $methods,
        private readonly PickupPointLookups $lookups,
        private readonly MapTokens $mapTokens,
        private readonly ApiProfileProvider $profiles,
        private readonly ShipmentPickupPointRepositoryInterface $points,
        private readonly RateLimiterFactory $cartLimiter,
        private readonly ClockInterface $clock,
        private readonly string $transport,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Confirms a point with the directory and stores it for the shipment.
     *
     * A point outside the shipping address country is not stored. A stored point stays when the
     * customer later changes the method within the same network or the address (ADR-0009, decision 11).
     *
     * @param OrderInterface $cart       the customer's cart from the cart context
     * @param int            $shipmentId shipment of that cart the block belongs to
     * @param string         $methodCode method currently chosen for the shipment in the form (not yet saved)
     * @param string         $pointId    point id reported by the map widget (untrusted)
     */
    public function select(OrderInterface $cart, int $shipmentId, string $methodCode, string $pointId): PickupPointSelection
    {
        $context = $this->prepare($cart, $shipmentId, $methodCode);
        if ($context instanceof PickupPointActionOutcome) {
            return new PickupPointSelection($context);
        }
        [$shipment, $provider, $profile] = $context;

        try {
            $lookup = $this->lookups->confirm($profile, $provider, $pointId);
        } catch (CheckoutCallRefusedException|PolkurierApiException $failure) {
            return new PickupPointSelection($this->refusalOutcome('select', $failure));
        }

        $point = $lookup->point;
        if (PickupPointLookupOutcome::NotFound === $lookup->outcome) {
            return new PickupPointSelection(PickupPointActionOutcome::NotFound);
        }
        if (null === $point || ($lookup->simulated && !ApiTransport::isSimulated($this->transport))) {
            return new PickupPointSelection(PickupPointActionOutcome::Rejected);
        }
        $country = $cart->getShippingAddress()?->getCountryCode();
        if (null === $country || strtoupper($country) !== $point->getCountryCode()) {
            return new PickupPointSelection(PickupPointActionOutcome::CountryMismatch, $point, $lookup->simulated);
        }

        try {
            $this->points->saveForCartShipment($shipment, $point, $profile->getEnvironment(), $lookup->simulated, $this->clock->now());
        } catch (PickupPointNotChangeableException) {
            return new PickupPointSelection(PickupPointActionOutcome::NotChangeable);
        }

        return new PickupPointSelection(PickupPointActionOutcome::Selected, $point, $lookup->simulated);
    }

    /**
     * Prepares the points map for the shipment: the account's map token and the widget filters.
     *
     * @param OrderInterface $cart       the customer's cart from the cart context
     * @param int            $shipmentId shipment of that cart the block belongs to
     * @param string         $methodCode method currently chosen for the shipment in the form (not yet saved)
     */
    public function openMap(OrderInterface $cart, int $shipmentId, string $methodCode): MapOpening
    {
        $context = $this->prepare($cart, $shipmentId, $methodCode);
        if ($context instanceof PickupPointActionOutcome) {
            return new MapOpening($context);
        }
        [, $provider, $profile] = $context;

        try {
            $token = $this->mapTokens->issue($profile);
        } catch (CheckoutCallRefusedException|PolkurierApiException $failure) {
            return new MapOpening($this->refusalOutcome('open_map', $failure));
        }

        $country = $cart->getShippingAddress()?->getCountryCode();

        return new MapOpening(
            PickupPointActionOutcome::MapReady,
            $token,
            $provider,
            null === $country ? null : strtoupper($country),
            $profile->getEnvironment(),
        );
    }

    /**
     * @return array{ShipmentInterface, string, ApiProfile}|PickupPointActionOutcome
     */
    private function prepare(OrderInterface $cart, int $shipmentId, string $methodCode): array|PickupPointActionOutcome
    {
        $cartId = $cart->getId();
        $channelCode = $cart->getChannel()?->getCode();
        $shipment = self::shipmentOf($cart, $shipmentId);
        if (OrderInterface::STATE_CART !== $cart->getState() || null === $cartId || null === $channelCode || null === $shipment) {
            return PickupPointActionOutcome::NotChangeable;
        }

        $method = $this->methods->resolve($channelCode, $methodCode);
        if (null === $method) {
            return PickupPointActionOutcome::NotPointMethod;
        }

        if (!$this->consumeCartAttempt($cartId)) {
            return PickupPointActionOutcome::TooManyAttempts;
        }

        if (null === $method->provider) {
            $this->logger->warning('Checkout pickup point action for a service without a known map provider.', ['service_code' => $method->serviceCode]);

            return PickupPointActionOutcome::Unavailable;
        }

        try {
            $profile = $this->profiles->getProfile($channelCode, $this->profiles->getActiveEnvironment($channelCode));
        } catch (ConfigurationException $failure) {
            $this->logUnavailable('profile', $failure);

            return PickupPointActionOutcome::Unavailable;
        }

        return [$shipment, $method->provider, $profile];
    }

    private function consumeCartAttempt(mixed $cartId): bool
    {
        try {
            return $this->cartLimiter->create('cart_' . $cartId)->consume()->isAccepted();
        } catch (\Throwable $error) {
            // The shop budget and the shared guard still bound the API calls; a cache outage must not
            // take pickup points out of the checkout.
            $this->logger->warning('Could not check the cart attempt limit; the action is allowed.', ['limiter_exception' => $error::class]);

            return true;
        }
    }

    private static function shipmentOf(OrderInterface $cart, int $shipmentId): ?ShipmentInterface
    {
        foreach ($cart->getShipments() as $shipment) {
            if ($shipment->getId() === $shipmentId) {
                return $shipment;
            }
        }

        return null;
    }

    /**
     * A client over its own limit sees the same message as a cart over its attempts; every other
     * refusal or failure means Polkurier is unavailable for now.
     */
    private function refusalOutcome(string $action, CheckoutCallRefusedException|PolkurierApiException $failure): PickupPointActionOutcome
    {
        if ($failure instanceof CheckoutCallRefusedException && CheckoutCallRefusedException::REASON_CLIENT_LIMIT === $failure->reason) {
            return PickupPointActionOutcome::TooManyAttempts;
        }
        $this->logUnavailable($action, $failure);

        return PickupPointActionOutcome::Unavailable;
    }

    private function logUnavailable(string $action, \Throwable $failure): void
    {
        $context = ['action' => $action, 'failure' => $failure::class];
        if ($failure instanceof PolkurierApiException) {
            $context['correlation_id'] = $failure->getCorrelationId();
            $context['category'] = $failure->getCategory()->value;
        } elseif ($failure instanceof CheckoutCallRefusedException) {
            $context['reason'] = $failure->reason;
        }

        $this->logger->notice('Checkout pickup point action could not reach Polkurier.', $context);
    }
}
