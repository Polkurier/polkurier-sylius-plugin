<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * One carrier service an account may ship with, trimmed to what the plugin uses (ADR-0008).
 *
 * Built by the carrier catalog adapters from `available_carriers` and kept in the catalog snapshot
 * cache, so it must round-trip through a plain array. The constructor enforces the invariants the
 * admin panel and the shipping mapping rely on: a code of the documented shape, a printable
 * single-line display name of bounded length and point provider codes of the same shape. Cleaning
 * raw API text (trimming, cutting, dropping control characters) is the adapter's job; this class
 * only refuses what is still invalid.
 *
 * @internal
 */
final class Carrier
{
    /** Shape of a Polkurier service code (`servicecode`), e.g. `INPOST_PACZKOMAT`. */
    public const CODE_PATTERN = '/^[A-Z0-9_]{1,64}$/';

    public const NAME_MAX_LENGTH = 120;

    public const MAX_POINT_PROVIDERS = 16;

    /** @var list<string> */
    private readonly array $pointProviders;

    private readonly ServiceCapabilities $capabilities;

    private readonly PickupRules $pickupRules;

    private readonly ServiceOptions $options;

    /**
     * @param string           $code             service code quoted when pricing or ordering
     * @param string           $name             display name as reported by the API
     * @param bool             $foreignShipments whether the carrier ships abroad
     * @param PointRequirement $recipientPoint   pickup point requirement on the recipient side
     * @param PointRequirement $senderPoint      drop-off point requirement on the sender side
     * @param list<string>     $pointProviders   `points_map.available_providers` as reported: service codes of the point
     *                                           provider class, not map widget provider ids (see PointServiceRegistry)
     * @param ServiceCapabilities|null $capabilities what the account reports the service supports (ADR-0011 P8);
     *                                               null when not reported
     * @param PickupRules|null         $pickupRules  what the account reports about the courier pickup (ADR-0011 P10);
     *                                               null when not reported
     * @param ServiceOptions|null      $options      additional service flags and carrier fields the account reports (P13);
     *                                               null when not reported
     *
     * @throws InvalidCarrierException when a field breaks the invariants above
     */
    public function __construct(
        private readonly string $code,
        private readonly string $name,
        private readonly bool $foreignShipments = false,
        private readonly PointRequirement $recipientPoint = PointRequirement::Unknown,
        private readonly PointRequirement $senderPoint = PointRequirement::Unknown,
        array $pointProviders = [],
        ?ServiceCapabilities $capabilities = null,
        ?PickupRules $pickupRules = null,
        ?ServiceOptions $options = null,
    ) {
        if (!self::isValidCode($code)) {
            throw InvalidCarrierException::forField('code');
        }
        if (!self::isValidName($name)) {
            throw InvalidCarrierException::forField('name');
        }
        if (!array_is_list($pointProviders) || count($pointProviders) > self::MAX_POINT_PROVIDERS) {
            throw InvalidCarrierException::forField('point_providers');
        }
        foreach ($pointProviders as $provider) {
            if (!is_string($provider) || !self::isValidCode($provider)) {
                throw InvalidCarrierException::forField('point_providers');
            }
        }
        $this->pointProviders = array_values(array_unique($pointProviders));
        $this->capabilities = $capabilities ?? ServiceCapabilities::unknown();
        $this->pickupRules = $pickupRules ?? PickupRules::unknown();
        $this->options = $options ?? ServiceOptions::unknown();
    }

    /** Whether a string has the shape of a Polkurier service code. */
    public static function isValidCode(string $code): bool
    {
        return 1 === preg_match(self::CODE_PATTERN, $code);
    }

    /**
     * Rebuilds a carrier from toArray() output, e.g. a cached snapshot entry.
     *
     * The six fields of the first snapshot schema are required; `capabilities` (added in ADR-0011 P8
     * without bumping the schema version, D10) and `pickup` (P10, same rule) and `options` (P13, same rule) are read tolerantly: absent or
     * damaged, they are "unknown".
     *
     * @param array<mixed> $data
     *
     * @throws InvalidCarrierException when the array is not a carrier written by toArray()
     */
    public static function fromArray(array $data): self
    {
        $code = $data['code'] ?? null;
        $name = $data['name'] ?? null;
        $foreign = $data['foreign_shipments'] ?? null;
        $recipient = is_string($data['recipient_point'] ?? null) ? PointRequirement::tryFrom($data['recipient_point']) : null;
        $sender = is_string($data['sender_point'] ?? null) ? PointRequirement::tryFrom($data['sender_point']) : null;
        $providers = $data['point_providers'] ?? null;

        if (!is_string($code) || !is_string($name) || !is_bool($foreign) || null === $recipient || null === $sender || !is_array($providers)) {
            throw InvalidCarrierException::forField('array');
        }

        /** @var list<string> $pointProviders validated by the constructor */
        $pointProviders = $providers;

        return new self($code, $name, $foreign, $recipient, $sender, $pointProviders, ServiceCapabilities::fromArray($data['capabilities'] ?? null), PickupRules::fromArray($data['pickup'] ?? null), ServiceOptions::fromArray($data['options'] ?? null));
    }

    /**
     * Plain array form for caches; fromArray() reverses it.
     *
     * @return array{code: string, name: string, foreign_shipments: bool, recipient_point: string, sender_point: string, point_providers: list<string>, capabilities: array<string, mixed>, pickup: array<string, bool>, options: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'foreign_shipments' => $this->foreignShipments,
            'recipient_point' => $this->recipientPoint->value,
            'sender_point' => $this->senderPoint->value,
            'point_providers' => $this->pointProviders,
            'capabilities' => $this->capabilities->toArray(),
            'pickup' => $this->pickupRules->toArray(),
            'options' => $this->options->toArray(),
        ];
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function shipsAbroad(): bool
    {
        return $this->foreignShipments;
    }

    public function getRecipientPoint(): PointRequirement
    {
        return $this->recipientPoint;
    }

    public function getSenderPoint(): PointRequirement
    {
        return $this->senderPoint;
    }

    /**
     * @return list<string>
     */
    public function getPointProviders(): array
    {
        return $this->pointProviders;
    }

    public function getCapabilities(): ServiceCapabilities
    {
        return $this->capabilities;
    }

    public function getPickupRules(): PickupRules
    {
        return $this->pickupRules;
    }

    public function getOptions(): ServiceOptions
    {
        return $this->options;
    }

    private static function isValidName(string $name): bool
    {
        return '' !== trim($name) &&
            $name === trim($name) &&
            1 === preg_match('//u', $name) &&
            mb_strlen($name) <= self::NAME_MAX_LENGTH &&
            1 !== preg_match('/[\x00-\x1F\x7F]/', $name);
    }
}
