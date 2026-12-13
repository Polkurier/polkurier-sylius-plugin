<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\BankAccountVerification;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationFlow;
use Polkurier\SyliusPlugin\Sylius\Admin\Presenter\ActionResult;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where the payout account verification actions send the admin next, and the flash they leave (ADR-0021 W3).
 *
 * Every redirect is generated from a fixed route name (VerificationRoutes of the subject kind) and the subject id
 * only: the origin page (draft or bank account list), the statement page or the code page. No request parameter can
 * choose the target, so the actions cannot be used as an open redirect. Shared by the five verification actions; one
 * instance per kind of subject.
 *
 * @internal
 */
final class VerificationNavigator
{
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly VerificationRoutes $routes,
    ) {
    }

    /**
     * Redirect to the page the flow continues on: the origin page without a flow, the statement page while the
     * statement is not accepted, the code page otherwise.
     *
     * @param int                   $id   id of the subject (shipment or bank account)
     * @param VerificationFlow|null $flow flow after the step, as stored in the session
     */
    public function next(int $id, ?VerificationFlow $flow): RedirectResponse
    {
        return match (true) {
            null === $flow => $this->toOrigin($id),
            !$flow->accepted => $this->to($this->routes->statement, $id),
            default => $this->to($this->routes->code, $id),
        };
    }

    /**
     * Redirect to the statement page of the subject.
     *
     * @param int $id id of the subject
     */
    public function toStatement(int $id): RedirectResponse
    {
        return $this->to($this->routes->statement, $id);
    }

    /**
     * Redirect to the page the verification was started from: the draft of the shipment or the list of bank accounts.
     *
     * @param int $id id of the subject
     */
    public function toOrigin(int $id): RedirectResponse
    {
        return new RedirectResponse($this->originUrl($id));
    }

    /** URL of the POST action that sends the code. */
    public function sendUrl(int $id): string
    {
        return $this->url($this->routes->send, $id);
    }

    /** URL of the POST action that confirms the code. */
    public function confirmUrl(int $id): string
    {
        return $this->url($this->routes->confirm, $id);
    }

    /** URL of the page the admin returns to when cancelling. */
    public function originUrl(int $id): string
    {
        return $this->url($this->routes->origin, $id, $this->routes->originHasId);
    }

    /**
     * Adds the message as a flash of its type; does nothing without a flash-capable session.
     *
     * @param Request      $request current admin request
     * @param ActionResult $result  translated message and flash type
     */
    public function flash(Request $request, ActionResult $result): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($result->type, $result->message);
        }
    }

    private function to(string $route, int $id): RedirectResponse
    {
        return new RedirectResponse($this->url($route, $id));
    }

    private function url(string $route, int $id, bool $withId = true): string
    {
        return $this->urlGenerator->generate($route, $withId ? ['id' => $id] : []);
    }
}
