<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Status of a Polkurier order as `get_orders` reports it in `status_code` (R8, ADR-0016).
 *
 * Domain vocabulary shared by the status snapshot, the polling policy and the admin badges. It is built from
 * the raw code the adapter read; a code the plugin does not know becomes Unknown and the raw code is kept
 * next to it, so a new status on the service side never breaks a read (docs/api-contracts.md, "Statusy
 * Zlecenia"). `PZ` is a filter value only and never comes back in a row, so it has no case here.
 *
 * Only Cancelled is final: the service has no guard for final statuses and re-checks delivered orders for a
 * while (ADR-0016, "Korekty po S0"), so Delivered is handled by the polling policy, not by this enum.
 *
 * @internal
 */
enum PolkurierOrderStatus: string
{
    /** Saved, waiting for payment; the sandbox status right after create_order. */
    case Pending = 'O';

    /** Saved, no carrier status yet. */
    case Confirmed = 'P';

    /** Waybill generated, waiting for the courier. */
    case AwaitingPickup = 'OC';

    case InTransit = 'WP';
    case Delivered = 'D';

    /** Return to sender; final in practice, but the service may still change it. */
    case Returned = 'Z';

    /** Delivery problem; not final, may go back to InTransit. */
    case Exception = 'W';

    case Cancelled = 'A';

    /** A code the plugin does not know, or no code at all. */
    case Unknown = '';

    /**
     * Reads a raw status code; null, empty and unknown codes become Unknown.
     *
     * @param string|null $code raw `status_code`, already sanitized by the adapter
     *
     * @return self the matching status, or Unknown
     */
    public static function fromCode(?string $code): self
    {
        if (null === $code || '' === $code) {
            return self::Unknown;
        }

        return self::tryFrom($code) ?? self::Unknown;
    }

    /**
     * Whether no later status can follow, so polling may stop for good.
     *
     * @return bool true for Cancelled only
     */
    public function isFinal(): bool
    {
        return self::Cancelled === $this;
    }
}
