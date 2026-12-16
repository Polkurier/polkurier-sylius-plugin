<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

use Polkurier\SyliusPlugin\Domain\PickupPoint\InvalidPickupPointException;
use Polkurier\SyliusPlugin\Domain\PickupPoint\PickupPoint;

/**
 * The only place that knows the shape of `polkurier_shipment.sent_point` (ADR-0035 K17): the pickup point an order was
 * sent to, frozen at the claim.
 *
 * Infrastructure helper shared by DoctrineShipmentSubmissionStore (writes it) and DoctrineCustomerPickupPointReader
 * (shows it to the customer). It holds public point data only: network, id, name and address. Never the environment,
 * the cash on delivery flag or any recipient data, so the customer-facing read never touches personal data. The read
 * is tolerant: anything that is not a valid PickupPoint is null, and the caller treats it as "no point".
 *
 * @internal
 */
final class SentPointJson
{
    /** Shape version, so a later change of the shape can be told apart from this one. */
    private const VERSION = 1;

    private function __construct()
    {
    }

    /**
     * The column value of a point.
     *
     * @param PickupPoint $point the recipient point the request carries
     *
     * @return string the JSON to store
     */
    public static function encode(PickupPoint $point): string
    {
        return json_encode([
            'v' => self::VERSION,
            'provider' => $point->getProvider(),
            'id' => $point->getId(),
            'name' => $point->getName(),
            'street' => $point->getStreet(),
            'city' => $point->getCity(),
            'postcode' => $point->getPostcode(),
            'country' => $point->getCountryCode(),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * The point of a column value, as the driver returned it.
     *
     * @param mixed $value the stored JSON (or NULL)
     *
     * @return PickupPoint|null the point, or null when the value is NULL, not this shape or not a valid point
     */
    public static function decode(mixed $value): ?PickupPoint
    {
        if (!is_string($value) || '' === $value) {
            return null;
        }

        try {
            $data = json_decode($value, true, 2, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || self::VERSION !== ($data['v'] ?? null)) {
            return null;
        }
        $text = static fn (string $field): string => is_string($data[$field] ?? null) ? $data[$field] : '';

        try {
            return new PickupPoint($text('provider'), $text('id'), $text('name'), $text('street'), $text('city'), $text('postcode'), $text('country'));
        } catch (InvalidPickupPointException) {
            return null;
        }
    }
}
