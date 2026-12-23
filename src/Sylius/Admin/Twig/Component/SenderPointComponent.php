<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Polkurier\SyliusPlugin\Application\PickupPoint\OpenAdminPointsMap;
use Polkurier\SyliusPlugin\Application\PickupPoint\PointsMapOutcome;
use Polkurier\SyliusPlugin\Application\Port\SimulatedPickupPointCatalog;
use Polkurier\SyliusPlugin\Application\Sender\ConfirmSenderPoint;
use Polkurier\SyliusPlugin\Application\Sender\PointConfirmationScope;
use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\SenderRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\SenderPointPresenter;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Polkurier\SyliusPlugin\Sylius\PickupPoint\PointsMapAssets;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Sylius\TwigHooks\LiveComponent\HookableLiveComponentTrait;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Drop-off point" card of the sender edit page as a live component (ADR-0037, P11d).
 *
 * Sylius admin adapter shown under the sender form (Twig hook `polkurier_sylius_admin.sender.update.content`). It shows
 * the stored point and its confirmation, keeps the "Confirm point" POST form (ConfirmSenderPointAction) and, with
 * `admin_points_map.enabled`, offers the Polkurier points map for one drop-off network chosen in the card. The
 * `openMap` action hands the map token to the plugin's static script (`public/checkout-pickup-point.js`) in the browser
 * event PointsMapAssets::MAP_EVENT with the point functions ['send'], so the token reaches the admin only in the
 * response of that POST, never in the page HTML or the props. The point confirmed on the map, or picked from the
 * simulated list of the `mock` transport, comes back through the `choose` action: only its id is taken from the
 * browser; the carrier is asked (ConfirmSenderPoint, which also requires the point to accept parcels) and only then
 * the network, point id and confirmation are stored at once, guarded by the sender version the page showed
 * (SenderRepositoryInterface::storeConfirmedPoint()). A stored point reloads the page with a flash, so unsaved changes
 * in the form above are lost (the card says so); every other outcome is shown in the card and nothing is stored.
 *
 * Every action checks the administrator role and the CSRF token of the "Confirm point" action, bound to the sender id,
 * before the sender is loaded; the channel always comes from the stored sender, and the session is released before the
 * API is asked. Props are the sender id, its version and the chosen network: no address or other sender data.
 *
 * @internal
 */
#[AsLiveComponent]
final class SenderPointComponent
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use HookableLiveComponentTrait;

    /** Key of the card's map elements and of the browser event's `methodCode` (the script keys blocks by it). */
    public const MAP_KEY = 'sender';

    /** Point functions the drop-off map filters by: points where a sender may hand parcels over. */
    public const MAP_FUNCTIONS = ['send'];

    #[LiveProp]
    public ?int $senderId = null;

    /** Version of the stored sender the page showed; a newer one means someone saved it meanwhile. */
    #[LiveProp]
    public ?int $version = null;

    /** Drop-off network chosen in the card; untrusted, checked against PointServiceRegistry::senderProviders(). */
    #[LiveProp(writable: true)]
    public string $provider = '';

    /** Outcome of an action that stored nothing; not a prop, so it is gone after the next render. */
    public ?ActionResult $result = null;

    private ?SenderInterface $sender = null;

    /**
     * @param SenderRepositoryInterface<SenderInterface> $senders the sender repository
     */
    public function __construct(
        private readonly AdminRequestGuard $guard,
        private readonly SenderRepositoryInterface $senders,
        private readonly ConfirmSenderPoint $confirmSenderPoint,
        private readonly PointConfirmationScope $scope,
        private readonly ClockInterface $clock,
        private readonly OpenAdminPointsMap $maps,
        private readonly PointsMapAssets $mapAssets,
        private readonly PointServiceRegistry $pointServices,
        private readonly ?SimulatedPickupPointCatalog $simulatedPoints,
        private readonly SenderPointPresenter $presenter,
        private readonly LiveSessionRelease $session,
        private readonly RequestStack $requestStack,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly bool $mapEnabled,
    ) {
    }

    /**
     * Takes the version and the network from the stored sender on the first render.
     *
     * @param int|null $senderId id of the sender being edited
     */
    public function mount(?int $senderId = null): void
    {
        $this->senderId = $senderId;
        $sender = $this->sender();
        $this->version = $sender?->getVersion();
        $this->provider = $sender?->getPointProvider() ?? '';
    }

    /**
     * The "Choose on the map" button: on success the browser receives PointsMapAssets::MAP_EVENT with the map token,
     * the chosen network, the sender's country, the functions ['send'] and the widget files of the token's
     * environment; any other outcome is shown in the card. Nothing is stored here.
     *
     * @param string $token CSRF token of this sender (CsrfTokenIds::CONFIRM_SENDER_POINT_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the sender or its channel is unknown
     */
    #[LiveAction]
    public function openMap(#[LiveArg] string $token): void
    {
        [$sender, $channelCode] = $this->guarded($token);
        $provider = $this->chosenProvider();
        if (!$this->mapEnabled) {
            $this->result = $this->presenter->mapUnavailable();

            return;
        }
        if (null === $provider) {
            $this->result = $this->presenter->networkRequired();

            return;
        }

        $this->session->release();
        $opening = $this->maps->open($channelCode, $provider, $sender->getCountryCode(), 'sender');
        if (PointsMapOutcome::Ready !== $opening->outcome || null === $opening->token || null === $opening->environment) {
            $this->result = $this->presenter->mapOpening($opening);

            return;
        }

        $this->dispatchBrowserEvent(PointsMapAssets::MAP_EVENT, [
            'methodCode' => self::MAP_KEY,
            'token' => $opening->token->getToken(),
            'provider' => $opening->provider,
            'country' => $opening->countryCode,
            'functions' => self::MAP_FUNCTIONS,
            ...$this->mapAssets->forEnvironment($opening->environment),
        ]);
    }

    /**
     * A point confirmed on the map or picked from the simulated list: asked about with the carrier and, when it exists
     * and accepts parcels, stored with the chosen network and its confirmation. Returns a redirect to the sender edit
     * page (with a flash) when the point was stored or the sender was saved by someone else meanwhile; otherwise the
     * message is shown in the card.
     *
     * @param string $pointId point id from the map widget or the simulated list (untrusted)
     * @param string $token   CSRF token of this sender (CsrfTokenIds::CONFIRM_SENDER_POINT_PREFIX)
     *
     * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException for a non-administrator or an invalid token
     * @throws NotFoundHttpException                                              when the sender or its channel is unknown
     */
    #[LiveAction]
    public function choose(#[LiveArg] string $pointId, #[LiveArg] string $token): ?RedirectResponse
    {
        [, $channelCode] = $this->guarded($token);
        $provider = $this->chosenProvider();
        $pointId = trim($pointId);
        if (!$this->mapEnabled) {
            $this->result = $this->presenter->mapUnavailable();

            return null;
        }
        if (null === $provider) {
            $this->result = $this->presenter->networkRequired();

            return null;
        }
        if (!PickupPoint::isValidId($pointId)) {
            $this->result = $this->presenter->invalid();

            return null;
        }

        $this->session->release();
        $confirmation = ($this->confirmSenderPoint)($channelCode, $provider, $pointId);
        $environment = $confirmation->environment;
        if (!$confirmation->isConfirmed() || null === $environment) {
            $this->result = $this->presenter->notStored($confirmation);

            return null;
        }

        $stored = null !== $this->version && $this->senders->storeConfirmedPoint(
            (int) $this->senderId,
            $this->version,
            $provider,
            $pointId,
            $confirmation->pointName ?? '',
            \DateTimeImmutable::createFromInterface($this->clock->now()),
            $this->scope->of($environment),
        );

        return $this->reload($stored ? $this->presenter->stored($confirmation->simulated) : $this->presenter->conflict());
    }

    /** The stored sender, read once per request; null when it is gone. */
    public function sender(): ?SenderInterface
    {
        if (null === $this->sender && null !== $this->senderId) {
            $this->sender = $this->senders->find($this->senderId);
        }

        return $this->sender;
    }

    /**
     * Drop-off networks the card offers, in the order of PointServiceRegistry::SENDER_SERVICES.
     *
     * @return list<string>
     */
    public function networks(): array
    {
        return $this->pointServices->senderProviders();
    }

    /** Whether the card offers the map or the simulated list (switched on); reads no API. */
    public function isMapOffered(): bool
    {
        return $this->mapEnabled;
    }

    /**
     * Fictitious points offered instead of the map with the `mock` transport, for the chosen network.
     *
     * @return list<PickupPoint> empty with the `http` transport, when the map is off or no known network is chosen
     */
    public function simulatedPoints(): array
    {
        $provider = $this->chosenProvider();

        return !$this->mapEnabled || null === $provider || null === $this->simulatedPoints ? [] : $this->simulatedPoints->simulatedPoints($provider);
    }

    /** CSRF token id of the card's actions (the same as of the "Confirm point" POST action), for the template. */
    public function tokenId(): string
    {
        return CsrfTokenIds::CONFIRM_SENDER_POINT_PREFIX . (int) $this->senderId;
    }

    /**
     * Role and CSRF first, then the stored sender and its channel.
     *
     * @return array{SenderInterface, string}
     */
    private function guarded(string $token): array
    {
        $this->guard->assertAdministrator();
        $this->guard->assertCsrf($this->tokenId(), $token);
        $sender = $this->sender();
        $channelCode = $sender?->getChannel()?->getCode();
        if (null === $sender || null === $channelCode) {
            throw new NotFoundHttpException();
        }

        return [$sender, $channelCode];
    }

    private function chosenProvider(): ?string
    {
        return \in_array($this->provider, $this->networks(), true) ? $this->provider : null;
    }

    private function reload(ActionResult $result): RedirectResponse
    {
        $session = $this->requestStack->getCurrentRequest()?->hasSession() ? $this->requestStack->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_sender_update', ['id' => (int) $this->senderId]));
    }
}
