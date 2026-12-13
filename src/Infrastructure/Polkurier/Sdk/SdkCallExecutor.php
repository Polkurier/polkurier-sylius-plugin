<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\ApiHostGuard;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\GuardOutcome;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Guard\GuardPermit;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http\ApiUrlPolicy;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Single gateway through which every Polkurier SDK call of the plugin runs.
 *
 * For each call it: checks the profile URL against the host allowlist, asks the shared host guard
 * for admission, runs the SDK call on the profile's facade, tells the guard what happened, and turns
 * any SDK failure into a sanitized PolkurierApiException carrying a correlation id. Whether a request
 * reached the network is taken from the dispatch counter of the profile's HTTP client, which is what
 * makes the "may have been applied" answer of the exception trustworthy. A call the SDK accepted is
 * still a failure when its HTTP status is not 200: the SDK judges the envelope only, the API always
 * answers 200, so the body of such a response is discarded (API-04).
 *
 * Log records (meant for the `polkurier` channel) contain only the correlation id, operation, host,
 * environment, error category and sanitized codes. Never the login, token, request or response body,
 * nor the SDK exception message: those may contain recipient data or credentials.
 *
 * Adapters for individual ports (connection tester, orders, labels...) build on this class and keep
 * SDK DTOs inside the infrastructure layer.
 *
 * @internal
 */
final class SdkCallExecutor
{
    public function __construct(
        private readonly SdkWebserviceFactory $webserviceFactory,
        private readonly ApiUrlPolicy $urlPolicy,
        private readonly ApiHostGuard $guard,
        private readonly SdkExceptionMapper $exceptionMapper = new SdkExceptionMapper(),
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Runs one SDK call for the given profile under the URL policy and host guard.
     *
     * @template T
     *
     * @param ApiProfile                        $profile       account and endpoint the call is made for
     * @param ApiOperation                      $operation     the API method the callback invokes; must match it, as it drives
     *                                                         error mapping and logging
     * @param callable(PolkurierWebservice): T $call          performs exactly one SDK request on the given facade; the
     *                                                         HTTP status of that request is checked even when the SDK
     *                                                         returned a result
     * @param string|null                       $correlationId id to reuse, e.g. when the caller raises its own exception
     *                                                         for the same call; generated when null
     *
     * @return T the value returned by the callback
     *
     * @throws PolkurierApiException configuration problems, local refusals and every mapped API or transport failure
     */
    public function execute(ApiProfile $profile, ApiOperation $operation, callable $call, ?string $correlationId = null): mixed
    {
        $correlationId ??= CorrelationId::generate();
        $context = [
            'correlation_id' => $correlationId,
            'operation' => $operation->value,
            'host' => $profile->getHost(),
            'environment' => $profile->getEnvironment()->value,
        ];

        try {
            $this->urlPolicy->assertAllowed($profile, $operation, $correlationId);
            $permit = $this->guard->acquire($profile->getHost(), $operation, $correlationId);
        } catch (PolkurierApiException $refusal) {
            $this->logFailure('Polkurier API call refused before sending.', $refusal, $context);

            throw $refusal;
        }

        $connection = $this->webserviceFactory->connect($profile);
        $dispatchedBefore = $connection->client->getDispatchCount();
        $started = hrtime(true);

        try {
            $result = $call($connection->webservice);
        } catch (\Throwable $error) {
            $requestSent = $connection->client->getDispatchCount() > $dispatchedBefore;
            $mapped = $this->exceptionMapper->map($error, $operation, $requestSent, $correlationId);
            $this->settle($permit, self::outcomeOf($mapped), $context, self::retryAfterOf($mapped));
            $this->logFailure('Polkurier API call failed.', $mapped, $context + [
                'duration_ms' => self::elapsedMs($started),
                'sdk_exception' => $error::class,
            ]);

            throw $mapped;
        }

        // Outside the try block: the failure is already mapped and must not be mapped again as an unknown error.
        $statusFailure = $this->statusFailureOf($connection, $dispatchedBefore, $operation, $correlationId);
        if (null !== $statusFailure) {
            $this->settle($permit, self::outcomeOf($statusFailure), $context, self::retryAfterOf($statusFailure));
            $this->logFailure('Polkurier API call failed.', $statusFailure, $context + [
                'duration_ms' => self::elapsedMs($started),
                'response_envelope' => 'success',
            ]);

            throw $statusFailure;
        }

        $this->settle($permit, GuardOutcome::Responded, $context);
        $this->logger->info('Polkurier API call succeeded.', $context + ['duration_ms' => self::elapsedMs($started)]);

        return $result;
    }

    /**
     * Status check of a call the SDK accepted. Only a response of this call counts: the facade is shared per profile
     * and keeps the last response, so without a dispatch the stored one belongs to an earlier call.
     */
    private function statusFailureOf(SdkConnection $connection, int $dispatchedBefore, ApiOperation $operation, string $correlationId): ?PolkurierApiException
    {
        if ($connection->client->getDispatchCount() <= $dispatchedBefore) {
            return null;
        }
        $response = $connection->webservice->getLastResponse();

        return null === $response ? null : $this->exceptionMapper->mapResponseStatus($response, $operation, true, $correlationId);
    }

    /** Wait the server asked for in a 429 answer; a local refusal says nothing about the server. */
    private static function retryAfterOf(PolkurierApiException $failure): ?int
    {
        return $failure instanceof RateLimitedException && !$failure->isRefusedLocally() ? $failure->getRetryAfterSeconds() : null;
    }

    private static function outcomeOf(PolkurierApiException $failure): GuardOutcome
    {
        return match (true) {
            $failure instanceof RateLimitedException => GuardOutcome::RateLimited,
            !$failure->isRequestSent() => GuardOutcome::NotSent,
            $failure instanceof TransportException && TransportFailureKind::UnexpectedHttpStatus !== $failure->getKind() => GuardOutcome::NoResponse,
            default => GuardOutcome::Responded,
        };
    }

    /**
     * @param array<string, string> $context
     */
    private function settle(GuardPermit $permit, GuardOutcome $outcome, array $context, ?int $retryAfterSeconds = null): void
    {
        try {
            $this->guard->settle($permit, $outcome, $retryAfterSeconds);
        } catch (\Throwable $error) {
            // The call's own result stays authoritative; a lost settle at worst delays a probe or block.
            $this->logger->error('Could not record the Polkurier API call outcome in the host guard.', $context + [
                'outcome' => $outcome->name,
                'guard_exception' => $error::class,
            ]);
        }
    }

    /**
     * @param array<string, string|int> $context
     */
    private function logFailure(string $message, PolkurierApiException $failure, array $context): void
    {
        $context += [
            'category' => $failure->getCategory()->value,
            'request_sent' => $failure->isRequestSent(),
            'may_have_been_applied' => $failure->mayHaveBeenApplied(),
            'api_error_code' => $failure->getApiErrorCode(),
            'api_status_code' => $failure->getApiStatusCode(),
        ];
        if ($failure instanceof TransportException) {
            $context['transport_failure'] = $failure->getKind()->value;
            $context['http_status'] = $failure->getHttpStatus();
        }
        if ($failure instanceof RateLimitedException) {
            $context['retry_after_seconds'] = $failure->getRetryAfterSeconds();
            $context['refused_locally'] = $failure->isRefusedLocally();
        }

        $this->logger->warning($message, $context);
    }

    private static function elapsedMs(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
