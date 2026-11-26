<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Result\MapToken;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Issues the token the Polkurier points map widget needs in the customer's browser (`get_map_token`,
 * ADR-0009, decision 8).
 *
 * Port implemented by the SDK adapter (transport `http`) and the mock adapter. The token belongs to
 * the account of the given profile and is valid only on that environment's map host; it is meant for
 * the browser, but it must not reach logs or the HTML of a GET response. Adapters never cache; the
 * checkout use case does.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface MapTokenIssuer
{
    /**
     * @param ApiProfile $profile account of the channel's active environment
     *
     * @throws PolkurierApiException categorized and sanitized; a missing or malformed token is a
     *                               TransportException of kind MalformedResponse
     */
    public function issueToken(ApiProfile $profile): MapToken;
}
