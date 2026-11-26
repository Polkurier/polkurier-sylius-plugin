<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Query\CancellationTarget;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Port of `cancel_order` (R6b, ADR-0013 D4; named in ADR-0005 OrderCancellation): cancels one Polkurier order.
 *
 * Side-effecting, not idempotent (a second call answers with an error) and possibly partial: the service marks the
 * order cancelled before it calls the carrier, so an error after sending does not prove that nothing changed. An
 * implementation sends the request at most once and never retries; the caller must have recorded the cancellation
 * intent before calling. Errors of this method carry no API error code, so they cannot be told apart safely.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface OrderCancellation
{
    /**
     * Sends one `cancel_order` for the order and returns only when the service confirmed the cancellation
     * (`cancellation: true`).
     *
     * @param ApiProfile         $profile       profile of the environment recorded on the shipment, never the channel's current one
     * @param CancellationTarget $target        order number to cancel (and the description read by the mock only)
     * @param string             $correlationId correlation id recorded with the attempt, passed to the transport logs
     *
     * @throws PolkurierApiException categorized and sanitized; isRequestSent() and mayHaveBeenApplied() tell whether
     *                               the order may be cancelled; a missing or false `cancellation` is a MalformedResponse
     *                               that may have been applied
     */
    public function cancel(ApiProfile $profile, CancellationTarget $target, string $correlationId): void;
}
