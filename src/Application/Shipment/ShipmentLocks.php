<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Shipment;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Single owner of the per-shipment lock keys and TTLs (audit finding REF-01).
 *
 * Application layer. Every use case that mutates or calls the API for one shipment (create, reconcile, release,
 * cancel, refresh, tracking, additional order) takes the operation lock; label downloads take the separate label
 * lock, so a label download neither blocks nor is blocked by an operation. The keys are shared by all processes of
 * an installation, which is why the literals are pinned by a test. Collaborates with the Symfony LockFactory that
 * each consumer already injects; does not import any use case, so it adds no dependency cycle. The locks are not released
 * by their destructor: the caller releases them in a `finally` with LockRelease (audit ARCH-25).
 *
 * @internal
 */
final class ShipmentLocks
{
    public const OPERATION_PREFIX = 'polkurier_create_shipment_';

    /**
     * Longer than one guarded API call (max `timeouts.total` + 2 x CacheApiHostGuard::MAX_LOCK_WAIT_SECONDS) and
     * shorter than ShipmentRecord::STALE_AFTER_SECONDS. CreateShipment, the only use case with two calls under
     * the lock, refreshes it between them (comprehensive audit ARCH-04).
     */
    public const OPERATION_TTL_SECONDS = 90.0;

    public const LABEL_PREFIX = 'polkurier_shipment_label_';

    /** Longer than the slowest call the executor allows, so the lock never expires during one. */
    public const LABEL_TTL_SECONDS = 90.0;

    /** Prefix of the lock that serialises protocol downloads of one shipment (R7b, ADR-0033). */
    public const PROTOCOL_PREFIX = 'polkurier_shipment_protocol_';

    /** Lifetime of the protocol lock, matching the label lock. */
    public const PROTOCOL_TTL_SECONDS = 90.0;

    private function __construct()
    {
    }

    /**
     * Creates (without acquiring) the lock serialising operations on one shipment.
     *
     * @param LockFactory $factory    the installation's lock factory
     * @param int         $shipmentId local shipment id
     */
    public static function operation(LockFactory $factory, int $shipmentId): SharedLockInterface
    {
        return $factory->createLock(self::OPERATION_PREFIX . $shipmentId, self::OPERATION_TTL_SECONDS, autoRelease: false);
    }

    /**
     * Creates (without acquiring) the lock serialising label downloads of one shipment.
     *
     * @param LockFactory $factory    the installation's lock factory
     * @param int         $shipmentId local shipment id
     */
    public static function label(LockFactory $factory, int $shipmentId): SharedLockInterface
    {
        return $factory->createLock(self::LABEL_PREFIX . $shipmentId, self::LABEL_TTL_SECONDS, autoRelease: false);
    }

    /**
     * Creates (without acquiring) the lock serialising protocol downloads of one shipment. Separate from the label
     * lock, so the two buttons placed side by side do not refuse each other (ADR-0033).
     *
     * @param LockFactory $factory    the installation's lock factory
     * @param int         $shipmentId local shipment id
     */
    public static function protocol(LockFactory $factory, int $shipmentId): SharedLockInterface
    {
        return $factory->createLock(self::PROTOCOL_PREFIX . $shipmentId, self::PROTOCOL_TTL_SECONDS, autoRelease: false);
    }
}
