<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\MapTokenIssuer;
use Polkurier\SyliusPlugin\Application\Port\Result\MapToken;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * MapTokenIssuer of the default `mock` transport: a fixed, unsigned placeholder token flagged
 * `simulated`, without any network traffic. No map host accepts it; under the mock transport the
 * checkout shows the simulated picker instead of the map widget (ADR-0009, decision 16).
 *
 * @internal
 */
final class MockMapTokenIssuer implements MapTokenIssuer
{
    /** Header `{"alg":"none"}`, payload `{"simulated":true}`, no signature. */
    public const TOKEN = 'eyJhbGciOiJub25lIn0.eyJzaW11bGF0ZWQiOnRydWV9.';

    public function issueToken(ApiProfile $profile): MapToken
    {
        return new MapToken(self::TOKEN, true);
    }
}
