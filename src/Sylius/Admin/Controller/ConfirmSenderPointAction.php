<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Port\Result\PickupPointLookupOutcome;
use Polkurier\SyliusPlugin\Application\Sender\ConfirmSenderPoint;
use Polkurier\SyliusPlugin\Application\Sender\PointConfirmationScope;
use Polkurier\SyliusPlugin\Application\Sender\SenderPointConfirmation;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\SenderRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRouteAccessListener;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin action "confirm drop-off point" of a channel sender (ADR-0011 P10, decision 3).
 *
 * Sylius admin layer: POST only, administrators only, with a CSRF token bound to the sender id (checked
 * before the sender is loaded). Asks the ConfirmSenderPoint use case, with the channel of the stored
 * sender, whether the carrier knows the stored provider and point id, and records the confirmation only
 * when the point was found and the sender still has that point, together with the transport and
 * environment it was checked in (PointConfirmationScope) (a conditional UPDATE, so an edit made
 * while the carrier was asked is never marked confirmed). The session is released just before the carrier is asked
 * (ADR-0019 PERF-07). Always redirects back to the sender edit page with a flash;
 * the flash and the logs never contain the point id. Submitted form data other than the token is never read.
 *
 * @internal
 */
final class ConfirmSenderPointAction
{
    public const CSRF_TOKEN_PREFIX = 'polkurier_confirm_sender_point_';

    /**
     * @param SenderRepositoryInterface<SenderInterface> $senders the sender repository
     */
    public function __construct(
        private readonly SenderRepositoryInterface $senders,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly ConfirmSenderPoint $confirmSenderPoint,
        private readonly PointConfirmationScope $scope,
        private readonly ClockInterface $clock,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly LiveSessionRelease $sessionRelease,
    ) {
    }

    /**
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     * @throws NotFoundHttpException     when the sender does not exist
     */
    public function __invoke(Request $request, int $id): RedirectResponse
    {
        if (!$this->authorizationChecker->isGranted(AdminRouteAccessListener::REQUIRED_ROLE)) {
            throw new AccessDeniedHttpException();
        }
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_PREFIX . $id, (string) $request->request->get('_csrf_token')))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
        $sender = $this->senders->find($id);
        if (!$sender instanceof SenderInterface) {
            throw new NotFoundHttpException();
        }

        [$type, $message] = $this->confirm($id, $sender);

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }

        return new RedirectResponse($this->urlGenerator->generate('polkurier_sylius_admin_sender_update', ['id' => $id]));
    }

    /**
     * @return array{string, string} flash type and translated message
     */
    private function confirm(int $id, SenderInterface $sender): array
    {
        $provider = $sender->getPointProvider();
        $pointId = $sender->getPointId();
        $channelCode = $sender->getChannel()?->getCode();
        if (null === $provider || null === $pointId || null === $channelCode) {
            return ['error', $this->flash('incomplete')];
        }

        $this->sessionRelease->release();
        $confirmation = ($this->confirmSenderPoint)($channelCode, $provider, $pointId);
        if (null === $confirmation->outcome) {
            $category = $confirmation->errorCategory;

            return ['error', $this->flash('failed', [
                '%message%' => null === $category ? '' : $this->translator->trans($category->translationKey()),
                '%correlation_id%' => $confirmation->correlationId,
            ])];
        }

        return match ($confirmation->outcome) {
            PickupPointLookupOutcome::Found => $this->confirmed($id, $provider, $pointId, $confirmation),
            PickupPointLookupOutcome::NotFound => ['error', $this->flash('not_found')],
            PickupPointLookupOutcome::Rejected => ['error', $this->flash('rejected')],
        };
    }

    /**
     * @return array{string, string}
     */
    private function confirmed(int $id, string $provider, string $pointId, SenderPointConfirmation $confirmation): array
    {
        $at = \DateTimeImmutable::createFromInterface($this->clock->now());
        $environment = $confirmation->environment;
        if (null === $environment || !$this->senders->confirmPointIfUnchanged($id, $provider, $pointId, $confirmation->pointName ?? '', $at, $this->scope->of($environment))) {
            return ['warning', $this->flash('changed')];
        }

        return $confirmation->simulated ? ['info', $this->flash('confirmed_simulated')] : ['success', $this->flash('confirmed')];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function flash(string $key, array $parameters = []): string
    {
        return $this->translator->trans('polkurier_sylius.sender.point.' . $key, $parameters, 'flashes');
    }
}
