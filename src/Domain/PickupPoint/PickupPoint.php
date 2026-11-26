<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\PickupPoint;

use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;

/**
 * A recipient pickup point as the plugin keeps it on a shipment (ADR-0009, decisions 2 and 12).
 *
 * The snapshot the customer saw when choosing the point and the admin sees on the order: the map
 * widget provider (network), the point id quoted later as `point_id` in `create_order`, a display
 * address and the country checked against the shipping address. Built by the pickup point directory
 * adapters from `get_courier_point` (never from data sent by the browser) and rebuilt from the
 * database row. Cleaning raw API text is the adapter's job; the constructor only refuses what is
 * still invalid, so a stored point is always safe to render and to send.
 *
 * Only the provider, the id and the country identify the point. The texts are an optional display
 * snapshot: the service sends no name for most networks (InPost, DPD, Orlen, FedEx) and may send an
 * empty city, so views show getDisplayName() and getAddressParts().
 *
 * @internal
 */
final class PickupPoint
{
    /**
     * Shape of a point id: the service accepts up to 30 characters (`docs/api-contracts.md` 6.5,
     * conflict with the PDF limit of 10); the alphabet keeps ids safe in HTML attributes and logs.
     */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,30}\z/';

    public const NAME_MAX_LENGTH = 120;

    public const STREET_MAX_LENGTH = 120;

    public const CITY_MAX_LENGTH = 64;

    public const POSTCODE_MAX_LENGTH = 12;

    /**
     * @param string $provider    map widget provider listing the point, one of PointServiceRegistry::PROVIDERS
     * @param string $id          point id as returned by the API
     * @param string $name        name of the point as returned by the API; may be empty, see getDisplayName()
     * @param string $street      street line of the point address; may be empty when the API has none
     * @param string $city        city of the point; may be empty when the API has none
     * @param string $postcode    postal code as returned by the API (format varies by country)
     * @param string $countryCode ISO 3166-1 alpha-2 country of the point, upper case
     * @param bool   $cashOnDelivery whether the API reports the point as accepting cash on delivery
     *
     * @throws InvalidPickupPointException when a field breaks the invariants above
     */
    public function __construct(
        private readonly string $provider,
        private readonly string $id,
        private readonly string $name,
        private readonly string $street,
        private readonly string $city,
        private readonly string $postcode,
        private readonly string $countryCode,
        private readonly bool $cashOnDelivery = false,
    ) {
        if (!in_array($provider, PointServiceRegistry::PROVIDERS, true)) {
            throw InvalidPickupPointException::forField('provider');
        }
        if (!self::isValidId($id)) {
            throw InvalidPickupPointException::forField('id');
        }
        if (!self::isValidText($name, self::NAME_MAX_LENGTH, true)) {
            throw InvalidPickupPointException::forField('name');
        }
        if (!self::isValidText($street, self::STREET_MAX_LENGTH, true)) {
            throw InvalidPickupPointException::forField('street');
        }
        if (!self::isValidText($city, self::CITY_MAX_LENGTH, true)) {
            throw InvalidPickupPointException::forField('city');
        }
        if (!self::isValidText($postcode, self::POSTCODE_MAX_LENGTH, true)) {
            throw InvalidPickupPointException::forField('postcode');
        }
        if (1 !== preg_match('/^[A-Z]{2}\z/', $countryCode)) {
            throw InvalidPickupPointException::forField('country_code');
        }
    }

    /** Whether a string has the shape of a point id; used before any lookup of an id sent by the browser. */
    public static function isValidId(string $id): bool
    {
        return 1 === preg_match(self::ID_PATTERN, $id);
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Label to show for the point: its name, or its id when the network sends no name.
     *
     * The id is what the customer saw on the map and on the locker itself, so it is the natural
     * fallback; it is never empty and its alphabet is safe in HTML.
     *
     * @return string non-empty label
     */
    public function getDisplayName(): string
    {
        return '' !== $this->name ? $this->name : $this->id;
    }

    public function getStreet(): string
    {
        return $this->street;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function getPostcode(): string
    {
        return $this->postcode;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    /**
     * Postal code and city of the point, joined by a space and skipping whichever is empty.
     *
     * Exists so that every view (checkout, order summary, admin order) words the locality the same
     * way while the API leaves either part out for some networks.
     *
     * @return string the locality line, or an empty string when the API sent neither part
     */
    public function getLocality(): string
    {
        return implode(' ', array_filter([$this->postcode, $this->city], static fn (string $part): bool => '' !== $part));
    }

    /**
     * Lines of the display address: street, locality and country, without the empty ones.
     *
     * Views join them with a comma; the country is always present, so the list is never empty.
     *
     * @return list<string> non-empty address parts in display order
     */
    public function getAddressParts(): array
    {
        return array_values(array_filter(
            [$this->street, $this->getLocality(), $this->countryCode],
            static fn (string $part): bool => '' !== $part,
        ));
    }

    public function acceptsCashOnDelivery(): bool
    {
        return $this->cashOnDelivery;
    }

    /** Whether both values denote the same point of the same network, regardless of the address snapshot. */
    public function isSamePointAs(self $other): bool
    {
        return $this->provider === $other->provider && $this->id === $other->id;
    }

    private static function isValidText(string $value, int $maxLength, bool $allowEmpty): bool
    {
        if ('' === $value) {
            return $allowEmpty;
        }

        return $value === trim($value) &&
            1 === preg_match('//u', $value) &&
            mb_strlen($value) <= $maxLength &&
            1 !== preg_match('/[\x00-\x1F\x7F]/', $value);
    }
}
