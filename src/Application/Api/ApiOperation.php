<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * Polkurier WebService methods the plugin uses, keyed by their wire name (`apimethod`).
 *
 * Used by the error taxonomy to decide whether a failed call may have changed state on the
 * Polkurier side, and by logs and diagnostics to name the call without exposing its payload.
 *
 * @internal
 */
enum ApiOperation: string
{
    case Heartbeat = 'heartbeat';
    case TestAuth = 'test_auth_api';
    case AvailableCarriers = 'available_carriers';
    case OrderValuation = 'order_valuation_v2';
    case CreateOrder = 'create_order';
    case GetOrders = 'get_orders';
    case GetLabel = 'get_label';
    case GetStatus = 'get_status';
    case CancelOrder = 'cancel_order';
    case GetCourierPoint = 'get_courier_point';
    case GetMapToken = 'get_map_token';
    case GetCourierPickupTime = 'get_courier_pickup_time';

    /**
     * Whether a successful call changes state on the Polkurier side.
     *
     * Failures of mutating calls that may have reached the API must be reconciled, never
     * replayed blindly (docs/api-contracts.md, section 7).
     */
    public function isMutating(): bool
    {
        return match ($this) {
            self::CreateOrder, self::CancelOrder => true,
            default => false,
        };
    }
}
