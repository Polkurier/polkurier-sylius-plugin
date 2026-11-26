<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig\Component;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Closes the admin session before a live action calls the Polkurier API (ADR-0014 W7b-D5).
 *
 * Shared by the live islands of the shipment draft page (pickup windows, service comparison and quote): PHP sessions
 * are locked for the whole request, so without this every other request of the same administrator would wait up to
 * the API timeout. The session is saved, not destroyed; a later read (CSRF token in the template, a flash message)
 * reopens it.
 *
 * @internal
 */
final class LiveSessionRelease
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    /**
     * Saves and closes the session of the current request when it was started; does nothing otherwise.
     */
    public function release(): void
    {
        $session = $this->requestStack->getCurrentRequest()?->hasSession() ? $this->requestStack->getSession() : null;
        if (null !== $session && $session->isStarted()) {
            $session->save();
        }
    }
}
