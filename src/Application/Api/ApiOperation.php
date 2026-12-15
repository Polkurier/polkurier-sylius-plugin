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
    case GetProtocol = 'get_protocol';
    case GetStatus = 'get_status';
    case CancelOrder = 'cancel_order';
    case GetCourierPoint = 'get_courier_point';
    case GetMapToken = 'get_map_token';
    case GetCourierPickupTime = 'get_courier_pickup_time';
    case GetSystemInfo = 'get_system_info';
    case GetAccountInfo = 'get_account_info';
    case GetBankAccounts = 'get_bank_accounts';
    case SaveBankAccount = 'save_bank_account';
    case TwoFactorTokenRegister = 'two_factor_token_register';
    case TwoFactorTokenResend = 'two_factor_token_resend';

    /**
     * Whether a successful call changes state on the Polkurier side.
     *
     * Failures of mutating calls that may have reached the API must be reconciled, never
     * replayed blindly (docs/api-contracts.md, section 7). `save_bank_account` verifies or adds a payout
     * account (ADR-0021 W3). The two-factor calls send a message but leave no state that needs
     * reconciliation: a lost token only costs a new one.
     */
    public function isMutating(): bool
    {
        return match ($this) {
            self::CreateOrder, self::CancelOrder, self::SaveBankAccount => true,
            default => false,
        };
    }
}
