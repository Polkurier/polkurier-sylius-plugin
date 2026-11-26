<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\AuthenticationFailedException;
use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Application\Port\Result\CredentialsVerificationResult;
use Polkurier\SyliusPlugin\Application\Port\Result\HeartbeatResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\Dto\Request\AuthorizationMessage;
use Polkurier\Webservice\PolkurierWebservice;

/**
 * ConnectionTester talking to the real Polkurier API through the SDK (transport `http`).
 *
 * Both checks are read-only (`heartbeat`, `test_auth_api`) and run through SdkCallExecutor, so they
 * obey the host allowlist and the shared rate-limit guard like any other call.
 *
 * @internal
 */
final class SdkConnectionTester implements ConnectionTester
{
    public function __construct(
        private readonly SdkCallExecutor $executor,
    ) {
    }

    public function ping(ApiProfile $profile): HeartbeatResult
    {
        $heartbeat = $this->executor->execute(
            $profile,
            ApiOperation::Heartbeat,
            static fn (PolkurierWebservice $webservice) => $webservice->utils()->heartbeat(),
        );

        return new HeartbeatResult(
            null === $heartbeat->time ? null : \DateTimeImmutable::createFromInterface($heartbeat->time),
            false,
        );
    }

    public function verifyCredentials(ApiProfile $profile): CredentialsVerificationResult
    {
        $correlationId = CorrelationId::generate();
        $confirmation = $this->executor->execute(
            $profile,
            ApiOperation::TestAuth,
            static fn (PolkurierWebservice $webservice) => $webservice->utils()->testAuthApi(
                new AuthorizationMessage($profile->getToken(), $profile->getLogin()),
            ),
            $correlationId,
        );

        // The SDK reports rejected credentials as an exception; a success envelope saying
        // "not authorized" is still a rejection and must not pass as a working account.
        if (!$confirmation->authorized) {
            throw new AuthenticationFailedException(ApiOperation::TestAuth, true, $correlationId);
        }

        return new CredentialsVerificationResult(false);
    }
}
