<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

/**
 * Whether the Sylius order and shipment states allow preparing and creating a Polkurier order (ADR-0014 D1, D2;
 * replaces the `new` + `ready` rule of ADR-0011 D11).
 *
 * "Not yet sent to Polkurier" is decided elsewhere, by the submission store (no order or an active `draft` row).
 * This policy only looks at the Sylius states, on an allow list: a shipment an admin already marked as shipped
 * in Sylius stays editable, with a warning, because it may still have no Polkurier order; any other state
 * (cancelled, cart, a state added by the shop) closes the draft. Shared by the draft page, its POST actions,
 * the order page block and PrepareShipmentDraft, so that the rule exists once.
 *
 * @internal
 */
enum DraftEligibility
{
    /** New order with a ready shipment: the regular case. */
    case Open;

    /** Shipment already marked as shipped (or order fulfilled): editable, but creating the order needs an explicit acknowledgement (D2). */
    case OpenWithWarning;

    /** Any other order or shipment state: read only, no order may be created. */
    case Closed;

    private const ORDER_STATES = ['new', 'fulfilled'];

    private const SHIPMENT_STATES = ['ready', 'shipped'];

    /**
     * Eligibility for the given Sylius states.
     *
     * @param string|null $orderState    Sylius order state, e.g. `new`, `fulfilled`, `cancelled`
     * @param string|null $shipmentState Sylius shipment state, e.g. `ready`, `shipped`, `cancelled`
     *
     * @return self Closed for every state outside the allow list, including null and states unknown to the plugin
     */
    public static function of(?string $orderState, ?string $shipmentState): self
    {
        if (!\in_array($orderState, self::ORDER_STATES, true) || !\in_array($shipmentState, self::SHIPMENT_STATES, true)) {
            return self::Closed;
        }

        return 'new' === $orderState && 'ready' === $shipmentState ? self::Open : self::OpenWithWarning;
    }

    /** Whether the draft may be edited and an order created (the latter needs the acknowledgement when isWarned()). */
    public function isOpen(): bool
    {
        return self::Closed !== $this;
    }

    /** Whether the shipment is already marked as shipped in Sylius, so creating an order must be acknowledged. */
    public function isWarned(): bool
    {
        return self::OpenWithWarning === $this;
    }
}
