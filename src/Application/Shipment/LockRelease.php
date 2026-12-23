<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Shipment;

use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockInterface;

/**
 * Releases the locks of the use cases without ever replacing their result (audit ARCH-25).
 *
 * Application layer. A lock is released in a `finally`, after the operation has already been stored or sent. An exception
 * thrown there, because a remote lock store went away meanwhile, would hide that result and skip the events and e-mails
 * that follow. Works together with the locks being created with `autoRelease: false` (ShipmentLocks and the owners of the
 * run and flow locks): otherwise the destructor of the lock would try again and throw outside any `try`. A key that could
 * not be deleted expires with its TTL; until then the next operation is refused as busy.
 *
 * @internal
 */
final class LockRelease
{
    private function __construct()
    {
    }

    /**
     * Releases the lock, or logs a warning when the store fails; never throws.
     *
     * Catches every Throwable, because Symfony wraps only a part of the store's failures in LockReleasingException. The log
     * holds the class of the failure only: its text may contain the store's address and the key an account identifier.
     *
     * @param LockInterface   $lock          lock acquired by the caller
     * @param LoggerInterface $logger        the caller's `polkurier` channel logger
     * @param string          $correlationId correlation id of the operation the lock guarded
     * @param int|null        $shipmentId    Sylius shipment the lock belongs to; null for a run or flow lock
     */
    public static function quietly(LockInterface $lock, LoggerInterface $logger, string $correlationId, ?int $shipmentId = null): void
    {
        try {
            $lock->release();
        } catch (\Throwable $exception) {
            $context = ['correlation_id' => $correlationId, 'exception_class' => get_debug_type($exception)];
            if (null !== $shipmentId) {
                $context['shipment_id'] = $shipmentId;
            }
            $logger->warning('Polkurier lock could not be released; it expires by itself.', $context);
        }
    }
}
