<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Carrier;

/**
 * What one account's carrier list says about the courier pickup of a service (ADR-0011 P10): whether
 * `create_order` needs a pickup date and hours, and whether the merchant may skip ordering a courier
 * (`nocourierorder`: call the courier by phone or drop the parcel at a point).
 *
 * Read from the `pickup` block of `available_carriers` and stored in the catalog snapshot next to the
 * carrier, tolerantly (D10): a snapshot fetched before P10 or a garbled block gives "unknown", and the
 * draft then warns instead of guessing. A flag is true only when the API said so explicitly.
 * fromArray() never throws.
 *
 * @internal
 */
final class PickupRules
{
    public readonly bool $noCourierOrderDefault;

    /**
     * @param bool $reported                whether the entry had a `pickup` block at all
     * @param bool $dateRequired            `pickup.pickupdate` is required
     * @param bool $hoursRequired           `pickup.pickuptimefrom` or `pickup.pickuptimeto` is required
     * @param bool $noCourierOrderAvailable `pickup.nocourierorder.available`
     * @param bool $noCourierOrderDefault   `pickup.nocourierorder.default`, true only when also available
     */
    public function __construct(
        public readonly bool $reported = false,
        public readonly bool $dateRequired = false,
        public readonly bool $hoursRequired = false,
        public readonly bool $noCourierOrderAvailable = false,
        bool $noCourierOrderDefault = false,
    ) {
        $this->noCourierOrderDefault = $noCourierOrderDefault && $noCourierOrderAvailable;
    }

    /** Nothing reported: the pickup rules are skipped with a warning. */
    public static function unknown(): self
    {
        return new self();
    }

    /** Whether the courier pickup needs anything chosen in the draft. */
    public function needsPickup(): bool
    {
        return $this->dateRequired || $this->hoursRequired;
    }

    /**
     * The same rules with "no courier order" as the default, for a service the plugin treats that way whatever the
     * carrier list says (PointServiceRegistry::skipsCourierByDefault()). Without `nocourierorder.available` the default
     * stays false, so the plugin never asks for something the account does not offer.
     */
    public function withNoCourierOrderDefault(): self
    {
        return new self($this->reported, $this->dateRequired, $this->hoursRequired, $this->noCourierOrderAvailable, true);
    }

    /**
     * Rebuilds the rules from toArray() output; anything unreadable becomes "unknown" instead of an error.
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || true !== ($data['reported'] ?? null)) {
            return self::unknown();
        }

        return new self(
            true,
            true === ($data['date_required'] ?? null),
            true === ($data['hours_required'] ?? null),
            true === ($data['no_courier_order_available'] ?? null),
            true === ($data['no_courier_order_default'] ?? null),
        );
    }

    /**
     * Plain array form for the snapshot cache; fromArray() reverses it.
     *
     * @return array{reported: bool, date_required: bool, hours_required: bool, no_courier_order_available: bool, no_courier_order_default: bool}
     */
    public function toArray(): array
    {
        return [
            'reported' => $this->reported,
            'date_required' => $this->dateRequired,
            'hours_required' => $this->hoursRequired,
            'no_courier_order_available' => $this->noCourierOrderAvailable,
            'no_courier_order_default' => $this->noCourierOrderDefault,
        ];
    }
}
