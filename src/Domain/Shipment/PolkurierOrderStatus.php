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

    /**
     * The statuses a shop may e-mail its customers about (ADR-0027 K3), in the order the admin form lists them.
     * Saved, waiting and cancelled statuses are never e-mailed: they say nothing the customer can act on.
     *
     * @return list<self> InTransit, Delivered, Exception, Returned
     */
    public static function customerEmailStatuses(): array
    {
        return [self::InTransit, self::Delivered, self::Exception, self::Returned];
    }

    /**
     * Whether a customer e-mail may be sent about this status (ADR-0027 K3).
     *
     * @return bool true for InTransit, Delivered, Exception and Returned
     */
    public function isCustomerEmailStatus(): bool
    {
        return in_array($this, self::customerEmailStatuses(), true);
    }

    /**
     * Whether a customer e-mail about this status ends the e-mails of the order (ADR-0027 K4): after "delivered" or
     * "returned" the customer hears nothing more, even when the service later reports another status.
     *
     * @return bool true for Delivered and Returned
     */
    public function endsCustomerEmails(): bool
    {
        return self::Delivered === $this || self::Returned === $this;
    }
}
