<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationListResult;
use Polkurier\SyliusPlugin\Application\Port\Result\ValuationResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Shipment\InvalidShipmentRequestException;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * Price of one shipment draft for the service it names (`order_valuation_v2` with `returnvaluations`).
 *
 * Port from ADR-0005 and ADR-0011 (decisions 4 and 9), implemented by the SDK adapter (transport
 * `http`) and the mock adapter. The plugin prices only on an explicit admin POST action and never
 * stores the result (ADR-0011, decision 5). A quote does not guarantee that `create_order` will
 * accept the same payload.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface Valuation
{
    /**
     * Prices the request for its own service code.
     *
     * "No carrier can take this shipment" (`EMPTY_VALUATION`), a service that cannot carry it and a
     * service the account may not use are results, not exceptions.
     *
     * @param ApiProfile      $profile account and endpoint of the channel and environment in use
     * @param ShipmentRequest $request a request that passed ShipmentRequestValidator without errors
     *
     * @throws InvalidShipmentRequestException when the request holds a value the wire format cannot carry; nothing is sent
     * @throws PolkurierApiException           categorized and sanitized, e.g. ValidationFailedException or RateLimitedException
     */
    public function quote(ApiProfile $profile, ShipmentRequest $request): ValuationResult;

    /**
     * Prices every service the account can use for the request in one call (`order_valuation_v2` without `returnvaluations`).
     *
     * The request's own service code is sent but does not limit the list. Services that cannot carry the
     * shipment are absent; services the account may not use come back unavailable with a reason. An empty
     * list is a result ("no valuation"), not an exception.
     *
     * @param ApiProfile      $profile account and endpoint of the channel and environment in use
     * @param ShipmentRequest $request a request that passed ShipmentRequestValidator without errors
     *
     * @throws InvalidShipmentRequestException when the request holds a value the wire format cannot carry; nothing is sent
     * @throws PolkurierApiException           categorized and sanitized, e.g. ValidationFailedException or RateLimitedException
     */
    public function quoteAll(ApiProfile $profile, ShipmentRequest $request): ValuationListResult;
}
