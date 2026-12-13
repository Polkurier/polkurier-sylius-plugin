<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Sylius\Admin\Bulk\BulkReturnMemory;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Twig runtime of the shipment draft and Polkurier order pages that links back to the bulk shipping page the admin
 * came from (ADR-0028, follow-up of 2026-12-13).
 *
 * Sylius admin adapter, a thin layer over BulkReturnMemory behind BulkReturnExtension. Reads the session only, never the database or the API.
 *
 * @internal
 */
final class BulkReturnRuntime implements RuntimeExtensionInterface
{
    public function __construct(private readonly BulkReturnMemory $memory)
    {
    }

    /**
     * Route parameters of `polkurier_sylius_admin_bulk_shipments` for the shipment, or null when it is not part of the
     * admin's last bulk selection.
     *
     * @param mixed $shipmentId Sylius shipment id rendered by the page; anything but a positive int yields null
     *
     * @return array{ids: list<int>, source: string}|null
     */
    public function returnParameters(mixed $shipmentId): ?array
    {
        return \is_int($shipmentId) ? $this->memory->returnParametersFor($shipmentId) : null;
    }
}
