<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

/**
 * Result of one row of a bulk run as the session keeps it for the result panel (ADR-0028 K4, K11, K12).
 *
 * Codes and ids only: the Sylius shipment id and order number, the BulkRowOutcome value, the CreateShipment refusal or
 * failure category, sanitized API error code, recognised refusal reason code and hint code, the correlation id and two flags. Never names, addresses, the request
 * or any API text, so a session dump or a log line built from it holds no personal data.
 *
 * @internal
 */
final readonly class BulkRunResultRow
{
    /** Refusal of a ticked row the page did not offer for creation (not selectable, or not in the selection). */
    public const REFUSAL_NOT_SELECTABLE = 'not_selectable';

    /**
     * @param int         $shipmentId    Sylius shipment id
     * @param string      $orderNumber   Sylius order number ('' when unknown)
     * @param string      $outcome       BulkRowOutcome value
     * @param string|null $refusal       CreateShipmentRefusal value, or REFUSAL_NOT_SELECTABLE
     * @param string|null $createOutcome CreateShipmentOutcome value, when CreateShipment was called
     * @param string|null $category      ApiErrorCategory value of the failure, when there is one
     * @param string|null $apiCode       sanitized API error code, when there is one
     * @param string|null $correlationId correlation id of the row's attempt, when CreateShipment was called
     * @param bool        $simulated     the mock transport answered
     * @param bool        $unsaved       the order was created but could not be recorded locally
     * @param string|null $reason        RefusalReason value of a recognised refusal (ADR-0029); the code only, never the API's text
     * @param string|null $hint          CreateOrderHint value, derived from the failure when the row was stored
     */
    public function __construct(
        public int $shipmentId,
        public string $orderNumber,
        public string $outcome,
        public ?string $refusal = null,
        public ?string $createOutcome = null,
        public ?string $category = null,
        public ?string $apiCode = null,
        public ?string $correlationId = null,
        public bool $simulated = false,
        public bool $unsaved = false,
        public ?string $reason = null,
        public ?string $hint = null,
    ) {
    }
}
