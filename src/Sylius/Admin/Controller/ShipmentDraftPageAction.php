<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Sylius\Admin\Draft\ShipmentDraftPageRenderer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin page "Polkurier shipment draft" of one Sylius shipment (ADR-0011, decision 8).
 *
 * GET only, administrators only (ShipmentDraftAccess). Computes the draft locally and renders it with
 * the edit form (ShipmentDraftPageRenderer); it never calls the Polkurier API (quoting is the separate
 * POST action). The page shows recipient data, so the response is marked private and no-store.
 *
 * @internal
 */
final class ShipmentDraftPageAction
{
    public function __construct(
        private readonly ShipmentDraftAccess $access,
        private readonly ShipmentDraftPageRenderer $renderer,
    ) {
    }

    public function __invoke(int $id): Response
    {
        return $this->renderer->render($this->access->shipment($id));
    }
}
