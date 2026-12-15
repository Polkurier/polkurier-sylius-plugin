<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Security;

/**
 * Registry of the CSRF token ids of the plugin's admin actions (REF-14).
 *
 * Sylius admin layer: the page that renders a form (template, page renderer, live component) and the action that checks
 * it (through AdminRequestGuard) must use the same id, so every id is defined here once. A `*_PREFIX` is followed by the
 * subject id (shipment, channel settings, sender, bank account), which binds a token to one subject; the other ids are
 * complete. The actions keep their own `CSRF_TOKEN_PREFIX` / `*_TOKEN_ID` constants as aliases of these, for templates
 * (`constant()`) and callers that name the action. Changing a value invalidates every form open in a browser.
 * The shop pickup point token (PickupPointComponent) is not an admin token and is not listed here.
 *
 * @internal
 */
final class CsrfTokenIds
{
    // Shipment draft (followed by the shipment id).
    public const SHIPMENT_DRAFT_FORM_PREFIX = 'polkurier_shipment_draft_';

    public const QUOTE_DRAFT_PREFIX = 'polkurier_quote_draft_';

    public const COMPARE_DRAFT_PREFIX = 'polkurier_compare_draft_';

    public const RESET_DRAFT_PREFIX = 'polkurier_reset_draft_';

    public const RESTORE_DRAFT_SECTION_PREFIX = 'polkurier_restore_draft_section_';

    public const PICKUP_WINDOWS_PREFIX = 'polkurier_pickup_windows_';

    public const PICKUP_CHOICE_PREFIX = 'polkurier_pickup_choice_';

    public const RECIPIENT_POINT_PREFIX = 'polkurier_recipient_point_';

    // Submitted shipment (followed by the shipment id).
    public const SHIPMENT_CREATE_PREFIX = 'polkurier_shipment_create_';

    public const SHIPMENT_ADDITIONAL_PREFIX = 'polkurier_shipment_additional_';

    public const SHIPMENT_RECONCILE_PREFIX = 'polkurier_shipment_reconcile_';

    public const SHIPMENT_TRACKING_SYNC_PREFIX = 'polkurier_shipment_tracking_sync_';

    public const SHIPMENT_STATUS_REFRESH_PREFIX = 'polkurier_shipment_status_refresh_';

    public const SHIPMENT_LABEL_PREFIX = 'polkurier_shipment_label_';

    public const SHIPMENT_PROTOCOL_PREFIX = 'polkurier_shipment_protocol_';

    public const SHIPMENT_RELEASE_PREFIX = 'polkurier_shipment_release_';

    public const SHIPMENT_CANCEL_PREFIX = 'polkurier_shipment_cancel_';

    public const SHIPMENT_CANCEL_CHECK_PREFIX = 'polkurier_shipment_cancel_check_';

    public const SHIPMENT_CANCEL_RESOLVE_PREFIX = 'polkurier_shipment_cancel_resolve_';

    public const SHIPMENT_REMOTE_CANCEL_ACK_PREFIX = 'polkurier_shipment_remote_cancel_ack_';

    // Bank account verification (followed by the shipment id, or by BANK_ACCOUNT_INFIX and the bank account id).
    public const BANK_VERIFICATION_START_PREFIX = 'polkurier_bank_verification_start_';

    public const BANK_VERIFICATION_SEND_PREFIX = 'polkurier_bank_verification_send_';

    public const BANK_VERIFICATION_CONFIRM_PREFIX = 'polkurier_bank_verification_confirm_';

    /** Put between a bank verification prefix and a bank account id, so a shipment token of the same id never matches. */
    public const BANK_ACCOUNT_INFIX = 'account_';

    // Channel settings profile (followed by the channel settings id) and sender (followed by the sender id).
    public const TEST_CONNECTION_PREFIX = 'polkurier_test_connection_';

    public const REFRESH_CARRIERS_PREFIX = 'polkurier_refresh_carriers_';

    public const CONFIRM_SENDER_POINT_PREFIX = 'polkurier_confirm_sender_point_';

    // Complete ids (no subject).
    public const BULK_CREATE = 'polkurier_bulk_create';

    public const BULK_LABELS = 'polkurier_bulk_labels';

    public const BULK_PROTOCOLS = 'polkurier_bulk_protocols';

    public const PLUGIN_UPDATE_CHECK = 'polkurier_plugin_update_check';

    private function __construct()
    {
    }
}
