<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Twig\Component;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Closes the current session (admin or customer) before a live action calls the Polkurier API (ADR-0014 W7b-D5, ADR-0009).
 *
 * Shared by the live components of the admin shipment draft page and of the shop checkout pickup point block: PHP
 * sessions are locked for the whole request, so without this every other request of the same user would wait up to
 * the API timeout. A saved session releases the file lock; it is not destroyed, and a later read (CSRF token in the
 * template, a flash message) reopens it.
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
