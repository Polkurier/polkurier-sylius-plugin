<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Twig\Component;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Closes the current session (admin or customer) before a request calls the Polkurier API (ADR-0014 W7b-D5, ADR-0009,
 * ADR-0019 PERF-07).
 *
 * Shared by the live components of the admin shipment draft and channel settings pages, the admin POST actions that
 * call the API, and the shop checkout pickup point block: PHP sessions are locked for the whole request, so without
 * this every other request of the same user would wait up to the API timeout. A saved session releases the file lock;
 * it is not destroyed, and a later read (CSRF token in the template, a flash message, the security token written on
 * the response) reopens it and reads the file again, so writes made meanwhile by another tab are kept.
 *
 * Call it after the role and CSRF checks and the early exits, directly before the API call. Nothing may touch the
 * session between the release and the call, or the lock is taken again for the whole call.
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
