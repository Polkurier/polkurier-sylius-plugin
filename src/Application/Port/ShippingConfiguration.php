<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredBankAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredCoverAddress;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredParcelTemplate;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredSender;
use Polkurier\SyliusPlugin\Application\Port\Result\ConfiguredService;
use Polkurier\SyliusPlugin\Application\Port\Result\ShippingDefaults;

/**
 * Per-channel shipping configuration the shipment draft is built from (ADR-0011 D4, D5, decision 6).
 *
 * Read side of the admin resources: the default sender and parcel template of a channel (P3) and
 * the Polkurier service mapped to a Sylius shipping method (ADR-0008), the cash on delivery payment
 * methods and payout bank accounts of a channel (D6, D7, P7), the channel shipping defaults (P9) and the
 * label address templates (P11a).
 * Implemented on Doctrine; every method is one query and returns null (or the built-in defaults) when
 * nothing is configured, never throws for missing data.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ShippingConfiguration
{
    /** Default sender of the channel, or null when the channel has none. */
    public function defaultSender(string $channelCode): ?ConfiguredSender;

    /** Default parcel template of the channel, or null when the channel has none. */
    public function defaultParcelTemplate(string $channelCode): ?ConfiguredParcelTemplate;

    /** Polkurier service mapped to the shipping method in the channel, or null when unmapped. */
    public function serviceFor(string $channelCode, string $shippingMethodCode): ?ConfiguredService;

    /**
     * A sender of the channel chosen in a stored draft; null when it is gone or belongs to another
     * channel (ADR-0011, decision 6: the sender must belong to the order's channel).
     */
    public function senderOf(string $channelCode, int $senderId): ?ConfiguredSender;

    /**
     * Whether the payment method is marked as cash on delivery in the channel (D6). Sylius has no COD
     * flag (cash and bank transfer share the `offline` gateway), so only this mapping decides.
     */
    public function isCashOnDelivery(string $channelCode, string $paymentMethodCode): bool;

    /** Default COD payout bank account of the channel, or null when the channel has none (D6, D7). */
    public function defaultBankAccount(string $channelCode): ?ConfiguredBankAccount;

    /**
     * A bank account of the channel chosen in a stored draft; null when it is gone or belongs to
     * another channel (decision 6).
     */
    public function bankAccountOf(string $channelCode, int $bankAccountId): ?ConfiguredBankAccount;

    /**
     * Shipping defaults of the channel: weight unit, description template and default insurance (D5,
     * D12, P9). Never null: a channel without stored defaults, or with an unreadable value, gets the
     * built-in ones (ShippingDefaults::builtIn()) for that part, so a draft always has a weight unit.
     */
    public function shippingDefaults(string $channelCode): ShippingDefaults;

    /**
     * A label address template of the channel, chosen in a stored draft or pointed at by the channel
     * defaults (P11a); null when it is gone or belongs to another channel (decision 6).
     */
    public function coverAddressOf(string $channelCode, int $coverAddressId): ?ConfiguredCoverAddress;
}
