<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Remembers the last valid bulk selection of the admin, so the shipment draft pages of its shipments can offer a way
 * back to the bulk page (ADR-0028, follow-up of 2026-12-13).
 *
 * Sylius admin adapter written by BulkShipmentsPageAction and read by BulkReturnRuntime (Twig). Stores only integers:
 * the normalized ids, the source and the Sylius shipment ids of the selection, overwritten on every visit and never
 * larger than `bulk.max_shipments`; no names, addresses or other personal data. The link parameters are always built
 * from these stored integers, never from a URL, so the button cannot become an open redirect. A missing, closed or
 * garbled session simply gives no button.
 *
 * @internal
 */
final class BulkReturnMemory
{
    /** Not prefixed with `polkurier_sylius.`: the translation scanner would take it for a message key. */
    public const SESSION_KEY = 'polkurier_bulk_return';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly int $maxShipments,
    ) {
    }

    /**
     * Stores the selection, replacing the previous one; a refused or empty selection, or one over the limit, clears it.
     *
     * @param BulkSelection $selection what the bulk page just rendered
     */
    public function remember(BulkSelection $selection): void
    {
        try {
            $session = $this->requestStack->getSession();
            $shipmentIds = array_map(static fn (BulkSelectedShipment $shipment): int => $shipment->shipmentId, $selection->shipments);
            if (null !== $selection->refusal || [] === $shipmentIds || \count($selection->ids) > $this->maxShipments || \count($shipmentIds) > $this->maxShipments) {
                $session->remove(self::SESSION_KEY);

                return;
            }
            $session->set(self::SESSION_KEY, ['ids' => $selection->ids, 'source' => $selection->source, 'shipments' => $shipmentIds]);
        } catch (SessionNotFoundException) {
            // No session (stateless request): nothing to remember.
        }
    }

    /**
     * Route parameters of the bulk page when the shipment belongs to the remembered selection.
     *
     * @param int $shipmentId Sylius shipment id of the draft page
     *
     * @return array{ids: list<int>, source: string}|null null without a session, a selection or when the shipment is not part of it
     */
    public function returnParametersFor(int $shipmentId): ?array
    {
        try {
            $stored = $this->requestStack->getSession()->get(self::SESSION_KEY);
        } catch (SessionNotFoundException) {
            return null;
        }
        if (!\is_array($stored) || !self::isIntList($stored['ids'] ?? null) || !self::isIntList($stored['shipments'] ?? null)) {
            return null;
        }
        $source = $stored['source'] ?? null;
        if (BulkSelection::SOURCE_ORDERS !== $source && BulkSelection::SOURCE_SHIPMENTS !== $source) {
            return null;
        }
        if ([] === $stored['ids'] || \count($stored['ids']) > $this->maxShipments || !\in_array($shipmentId, $stored['shipments'], true)) {
            return null;
        }

        return ['ids' => $stored['ids'], 'source' => $source];
    }

    /** @phpstan-assert-if-true list<int> $value */
    private static function isIntList(mixed $value): bool
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!\is_int($item) || $item < 1) {
                return false;
            }
        }

        return true;
    }
}
