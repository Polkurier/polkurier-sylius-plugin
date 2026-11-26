<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Result\SubmittedOrder;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionIdentity;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * Port of `create_order` (R6, ADR-0005 OrderSubmission): creates one Polkurier order.
 *
 * Side-effecting and not idempotent on the service side. An implementation sends the request at most
 * once and never retries; the caller must have recorded the attempt's identity before calling.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface OrderSubmission
{
    /**
     * Sends one `create_order` with the attempt's external_* pair.
     *
     * @param ApiProfile         $profile       profile of the environment recorded on the shipment
     * @param ShipmentRequest    $request       request built from the draft
     * @param SubmissionIdentity $identity      external_application_id / external_order_id of this attempt
     * @param string             $correlationId correlation id recorded with the attempt
     *
     * @throws InvalidShipmentRequestException when the request cannot be expressed on the wire (nothing sent)
     * @throws PolkurierApiException           on any API, transport or configuration failure; its
     *                                         mayHaveBeenApplied() tells whether the order may exist
     */
    public function submit(ApiProfile $profile, ShipmentRequest $request, SubmissionIdentity $identity, string $correlationId): SubmittedOrder;
}
