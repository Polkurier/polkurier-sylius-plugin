<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\Query\PayoutAccount;
use Polkurier\SyliusPlugin\Application\Port\Result\TwoFactorChallenge;
use Polkurier\SyliusPlugin\Application\Port\TwoFactorChallenges;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\Dto\Request\TwoFactorToken\RegisterMessage;
use Polkurier\Webservice\Dto\Request\TwoFactorToken\ResendMessage;
use Polkurier\Webservice\Dto\Response\TwoFactorToken;
use Polkurier\Webservice\Enum\TwoFactorToken\TwoFactorNamespaceEnum;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * TwoFactorChallenges of the `http` transport: `two_factor_token_register` and `two_factor_token_resend` for the
 * `CHANGE_BANK_ACCOUNT_NUMBER` namespace over the typed SDK calls (ADR-0021 W3).
 *
 * Sits in the infrastructure layer behind the TwoFactorChallenges port. Each call goes through SdkCallExecutor
 * exactly once and is never retried: every register() sends a real code to the merchant. The answer is untrusted: a
 * token without a UUID id or without an expiry cannot be used and is a malformed response with requestSent true. The
 * token id is a secret of the flow and, like the code, never reaches a log or an exception message; only the sanitized
 * transport type (the SDK enum value) is passed on for display.
 *
 * @internal
 */
final class SdkTwoFactorChallenges implements TwoFactorChallenges
{
    /**
     * The token id is a UUID (OpenAPI `format: uuid`, any version, any letter case). It is sent back in later calls, so
     * anything else (control characters, spaces, free text, overlong values) is refused as a malformed response.
     */
    private const TOKEN_ID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D';

    /**
     * @param SdkCallExecutor $executor the shared executor of the plugin's SDK calls
     * @param LoggerInterface $logger   the `polkurier` channel
     */
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function register(ApiProfile $profile, PayoutAccount $account, string $correlationId): TwoFactorChallenge
    {
        $token = $this->executor->execute(
            $profile,
            ApiOperation::TwoFactorTokenRegister,
            static fn (PolkurierWebservice $webservice): TwoFactorToken => $webservice->twoFactorToken()->register(new RegisterMessage(TwoFactorNamespaceEnum::ChangeBankAccountNumber)),
            $correlationId,
        );

        return $this->challengeOf($token, $profile, ApiOperation::TwoFactorTokenRegister, $correlationId);
    }

    public function resend(ApiProfile $profile, PayoutAccount $account, #[\SensitiveParameter] string $challengeId, string $correlationId): TwoFactorChallenge
    {
        $token = $this->executor->execute(
            $profile,
            ApiOperation::TwoFactorTokenResend,
            static fn (PolkurierWebservice $webservice): TwoFactorToken => $webservice->twoFactorToken()->resend(new ResendMessage($challengeId)),
            $correlationId,
        );

        return $this->challengeOf($token, $profile, ApiOperation::TwoFactorTokenResend, $correlationId);
    }

    private function challengeOf(TwoFactorToken $token, ApiProfile $profile, ApiOperation $operation, string $correlationId): TwoFactorChallenge
    {
        $id = trim($token->id);
        if (1 !== preg_match(self::TOKEN_ID_PATTERN, $id) || null === $token->expiresAt) {
            $this->logger->warning('Polkurier ' . $operation->value . ' response holds no usable token.', [
                'correlation_id' => $correlationId,
                'operation' => $operation->value,
                'host' => $profile->getHost(),
                'environment' => $profile->getEnvironment()->value,
            ]);

            throw new TransportException($operation, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        return new TwoFactorChallenge($id, \DateTimeImmutable::createFromInterface($token->expiresAt), $token->transportMethod?->type?->value);
    }
}
