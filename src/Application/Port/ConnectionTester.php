<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Port;

use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Port\Result\CredentialsVerificationResult;
use Polkurier\SyliusPlugin\Application\Port\Result\HeartbeatResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Read-only diagnostics of a Polkurier profile, used by the "test connection" action.
 *
 * Neither call creates or changes anything at Polkurier. Failures are reported as categorized,
 * sanitized exceptions.
 *
 * @experimental Experimental extension point: may change in a minor 1.x release (ADR-0019 D14).
 */
interface ConnectionTester
{
    /**
     * Checks that the profile endpoint is reachable and speaks the API (`heartbeat`, sent
     * without credentials).
     *
     * @throws PolkurierApiException
     */
    public function ping(ApiProfile $profile): HeartbeatResult;

    /**
     * Checks that the API accepts the profile login and token (`test_auth_api`).
     *
     * @throws PolkurierApiException an AuthenticationFailedException when the credentials are rejected
     */
    public function verifyCredentials(ApiProfile $profile): CredentialsVerificationResult;
}
