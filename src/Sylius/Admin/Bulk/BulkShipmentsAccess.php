<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Sylius\Admin\Security\AdminRequestGuard;
use Polkurier\SyliusPlugin\Sylius\Admin\Security\CsrfTokenIds;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Shared entry check of the bulk shipping page and its two POST actions (ADR-0028 K19).
 *
 * Checks administrator access (on top of AdminRouteAccessListener) and, for a POST, the CSRF token of the action
 * before any form value is read or anything is loaded. Also parses the selection parameters (`ids[]`, `source`) of a
 * query or form the same way for all three actions; every other posted value is read by the action itself.
 *
 * @internal
 */
final class BulkShipmentsAccess
{
    /** CSRF token id of the "send selected" form. */
    public const CREATE_TOKEN_ID = CsrfTokenIds::BULK_CREATE;

    /** CSRF token id of the combined label forms. */
    public const LABELS_TOKEN_ID = CsrfTokenIds::BULK_LABELS;

    /** CSRF token id of the combined handover protocol forms (R7b-P2). */
    public const PROTOCOLS_TOKEN_ID = CsrfTokenIds::BULK_PROTOCOLS;

    public function __construct(
        private readonly AdminRequestGuard $guard,
    ) {
    }

    /**
     * @throws AccessDeniedHttpException when the user is not an administrator
     */
    public function assertAdministrator(): void
    {
        $this->guard->assertAdministrator();
    }

    /**
     * Entry check of a bulk POST: administrator and the `_csrf_token` field of the given token id.
     *
     * @param string $tokenId CREATE_TOKEN_ID, LABELS_TOKEN_ID or PROTOCOLS_TOKEN_ID
     *
     * @throws AccessDeniedHttpException when the user is not an administrator or the CSRF token is invalid
     */
    public function assertPost(Request $request, string $tokenId): void
    {
        $this->guard->assertPost($request, $tokenId);
    }

    /**
     * The selected ids of a query or form (`ids[]`), normalized.
     *
     * @param array<mixed> $parameters $request->query->all() or $request->request->all()
     *
     * @return list<int>
     */
    public static function ids(array $parameters): array
    {
        return BulkSelectionLoader::normalizeIds($parameters['ids'] ?? null);
    }

    /**
     * The source of a query or form: BulkSelection::SOURCE_SHIPMENTS, or SOURCE_ORDERS for anything else.
     *
     * @param array<mixed> $parameters $request->query->all() or $request->request->all()
     */
    public static function source(array $parameters): string
    {
        return BulkSelection::SOURCE_SHIPMENTS === ($parameters['source'] ?? null) ? BulkSelection::SOURCE_SHIPMENTS : BulkSelection::SOURCE_ORDERS;
    }
}
