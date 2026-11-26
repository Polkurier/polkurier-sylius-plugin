<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Pickup;

use Polkurier\SyliusPlugin\Application\Port\Query\PickupWindowQuery;

/**
 * Binds a chosen pickup day to the request it was fetched for (ADR-0011 P10).
 *
 * The pickup calendar depends on the service, the shipment type and the postcodes, so the fingerprint
 * hashes exactly the PickupWindowQuery fields. A stored choice whose fingerprint differs from the current
 * draft's is stale. Only a hash is stored, never the postcodes.
 *
 * @internal
 */
final class PickupFingerprint
{
    private function __construct()
    {
    }

    /**
     * SHA-256 hex digest (64 characters) of the query fields.
     *
     * The recipient country is appended only outside Poland, so fingerprints stored for Polish recipients before
     * the country became part of the query stay valid; a foreign recipient's choice is re-bound once, as its
     * query no longer carries `shipto`.
     */
    public static function of(PickupWindowQuery $query): string
    {
        $fields = [
            $query->serviceCode,
            $query->shipmentType->value,
            $query->senderPostcode,
            $query->recipientPostcode ?? '',
        ];
        if ('PL' !== $query->recipientCountry) {
            $fields[] = $query->recipientCountry;
        }

        return hash('sha256', implode("\x1F", $fields));
    }
}
