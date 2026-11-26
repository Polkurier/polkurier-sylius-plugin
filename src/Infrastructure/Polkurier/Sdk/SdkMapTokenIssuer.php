<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\MapTokenIssuer;
use Polkurier\SyliusPlugin\Application\Port\Result\MapToken;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * MapTokenIssuer of the `http` transport: one `get_map_token` call through the SDK (ADR-0009, decision 8).
 *
 * Runs through the checkout SdkCallExecutor. The answer must be a compact JWT of bounded length; an
 * empty or malformed value is a TransportException of kind MalformedResponse (the request was sent and
 * answered, so it counts against the budget like any other call). The token itself is never logged.
 *
 * @internal
 */
final class SdkMapTokenIssuer implements MapTokenIssuer
{
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function issueToken(ApiProfile $profile): MapToken
    {
        $correlationId = CorrelationId::generate();
        $token = $this->executor->execute(
            $profile,
            ApiOperation::GetMapToken,
            static fn (PolkurierWebservice $webservice): string => $webservice->geo()->getMapToken()->token,
            $correlationId,
        );

        if (!MapToken::isWellFormed($token)) {
            $this->logger->warning('Polkurier map token answer was rejected.', [
                'correlation_id' => $correlationId,
                'operation' => ApiOperation::GetMapToken->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
                'reason' => '' === $token ? 'token_missing' : 'token_malformed',
            ]);

            throw new TransportException(ApiOperation::GetMapToken, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        return new MapToken($token, false);
    }
}
