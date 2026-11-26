<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Mock;

use Polkurier\SyliusPlugin\Application\Port\ConnectionTester;
use Polkurier\SyliusPlugin\Application\Port\Result\CredentialsVerificationResult;
use Polkurier\SyliusPlugin\Application\Port\Result\HeartbeatResult;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;

/**
 * ConnectionTester of the default `mock` transport: answers without any network traffic.
 *
 * Every result is flagged `simulated`, so the admin UI can say plainly that no Polkurier server was
 * contacted. It accepts any well-formed profile; the profile itself is already validated by ApiProfile.
 *
 * @internal
 */
final class MockConnectionTester implements ConnectionTester
{
    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    public function ping(ApiProfile $profile): HeartbeatResult
    {
        return new HeartbeatResult($this->clock->now(), true);
    }

    public function verifyCredentials(ApiProfile $profile): CredentialsVerificationResult
    {
        return new CredentialsVerificationResult(true);
    }
}
