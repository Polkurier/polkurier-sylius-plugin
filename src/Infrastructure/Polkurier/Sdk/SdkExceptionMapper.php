<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\AuthenticationFailedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ServiceUnavailableException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnknownApiErrorException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\WireValueSanitizer;
use Polkurier\Webservice\Exception\ConnectionException;
use Polkurier\Webservice\Exception\InvalidArgumentException as SdkInvalidArgumentException;
use Polkurier\Webservice\Exception\MalformedResponseException;
use Polkurier\Webservice\Exception\ValidationException as SdkValidationException;
use Polkurier\Webservice\Exception\WebserviceException;
use Psr\Http\Message\ResponseInterface;

/**
 * Translates anything the Polkurier SDK throws into the plugin error taxonomy.
 *
 * This is the boundary that keeps SDK types and API texts inside the infrastructure layer: the
 * resulting exception carries only sanitized codes, never the SDK message or the SDK exception as
 * `previous` (both may contain response bodies with personal data). The mapping follows
 * docs/api-contracts.md, section 4: error code first, then status code, then the absence of both
 * (a business rejection). An HTTP status other than 200 wins over the body because the API itself
 * always answers 200; 429 at the HTTP level is treated as a rate limit.
 *
 * @internal
 */
final class SdkExceptionMapper
{
    /** Seconds to wait after TOO_MANY_REQUESTS, which carries no Retry-After (api-contracts, section 5). */
    public const REMOTE_BLOCK_SECONDS = 60;

    private const AUTHENTICATION_CODES = [
        'EMPTY_AUTH_DATA', 'EMPTY_LOGIN', 'EMPTY_TOKEN', 'ERROR_AUTH_DATA', 'TOKEN_IS_NO_ACTIV',
        'INVALID_AUTHORIZATION_METHOD', 'NON_LOGGED_USER', 'USER_DOES_NOT_EXIST',
    ];

    private const AUTHENTICATION_STATUSES = [4, 5, 6, 7, 8, 21];

    private const VALIDATION_CODES = ['VALIDATION_ERROR', 'PARAMETER_INVALID'];

    private const VALIDATION_STATUSES = [24, 26];

    private const UNAVAILABLE_CODES = ['MAINTENANCE_MODE', 'INTERNAL_SERVER_ERROR'];

    private const UNAVAILABLE_STATUSES = [22, 500];

    private const RATE_LIMIT_CODE = 'TOO_MANY_REQUESTS';

    private const RATE_LIMIT_STATUS = 429;

    public function __construct(
        private readonly WireValueSanitizer $sanitizer = new WireValueSanitizer(),
    ) {
    }

    /**
     * @param \Throwable   $error         whatever escaped the SDK call
     * @param ApiOperation $operation     the call that failed
     * @param bool         $requestSent   whether the HTTP client dispatched a request (counted by the
     *                                    transport, not inferred from the SDK exception type)
     * @param string       $correlationId id shared with the log record
     */
    public function map(\Throwable $error, ApiOperation $operation, bool $requestSent, string $correlationId): PolkurierApiException
    {
        $response = $this->responseOf($error);
        if (null !== $response && 200 !== $response->getStatusCode()) {
            return $this->mapHttpStatus($response, $operation, $requestSent, $correlationId);
        }

        return match (true) {
            $error instanceof SdkValidationException => new ValidationFailedException(
                $operation,
                $requestSent,
                $correlationId,
                fieldPaths: $this->sanitizer->fieldPaths(array_keys($error->getValidationErrors())),
            ),
            // Builder misuse or an unserializable payload: rejected by the SDK before sending.
            $error instanceof SdkInvalidArgumentException => new ValidationFailedException($operation, $requestSent, $correlationId),
            $error instanceof ConnectionException => new TransportException($operation, $requestSent, $correlationId, TransportFailureKind::Network),
            $error instanceof MalformedResponseException => new TransportException(
                $operation,
                $requestSent,
                $correlationId,
                TransportFailureKind::MalformedResponse,
                $response?->getStatusCode(),
            ),
            $error instanceof WebserviceException => $this->mapEnvelope($error, $operation, $requestSent, $correlationId),
            default => new UnknownApiErrorException($operation, $requestSent, $correlationId),
        };
    }

    private function mapHttpStatus(ResponseInterface $response, ApiOperation $operation, bool $requestSent, string $correlationId): PolkurierApiException
    {
        $status = $response->getStatusCode();
        if (self::RATE_LIMIT_STATUS === $status) {
            return new RateLimitedException(
                $operation,
                $requestSent,
                $correlationId,
                retryAfterSeconds: $this->sanitizer->retryAfterSeconds($response->getHeaderLine('Retry-After')) ?? self::REMOTE_BLOCK_SECONDS,
            );
        }

        return new TransportException($operation, $requestSent, $correlationId, TransportFailureKind::UnexpectedHttpStatus, $status);
    }

    private function mapEnvelope(WebserviceException $error, ApiOperation $operation, bool $requestSent, string $correlationId): PolkurierApiException
    {
        $envelope = $error->getErrorMessage();
        $code = $this->sanitizer->errorCode($envelope->errorCode);
        $status = $this->sanitizer->statusCode($envelope->statusCode);

        if (self::RATE_LIMIT_CODE === $code || (null === $code && self::RATE_LIMIT_STATUS === $status)) {
            return new RateLimitedException($operation, $requestSent, $correlationId, $code, $status, self::REMOTE_BLOCK_SECONDS);
        }
        if ($this->matches($code, $status, self::AUTHENTICATION_CODES, self::AUTHENTICATION_STATUSES)) {
            return new AuthenticationFailedException($operation, $requestSent, $correlationId, $code, $status);
        }
        if ($this->matches($code, $status, self::VALIDATION_CODES, self::VALIDATION_STATUSES)) {
            return new ValidationFailedException(
                $operation,
                $requestSent,
                $correlationId,
                $code,
                $status,
                $this->sanitizer->fieldPaths(array_keys($envelope->validationErrors ?? [])),
            );
        }
        if ($this->matches($code, $status, self::UNAVAILABLE_CODES, self::UNAVAILABLE_STATUSES)) {
            return new ServiceUnavailableException($operation, $requestSent, $correlationId, $code, $status);
        }
        if (null === $envelope->errorCode && null === $envelope->statusCode) {
            return new BusinessRejectionException($operation, $requestSent, $correlationId);
        }

        return new UnknownApiErrorException($operation, $requestSent, $correlationId, $code, $status);
    }

    /**
     * The error code decides when present; the status code is consulted only without one, so an
     * unknown code with a familiar number is not misclassified.
     *
     * @param list<string> $codes
     * @param list<int>    $statuses
     */
    private function matches(?string $code, ?int $status, array $codes, array $statuses): bool
    {
        if (null !== $code) {
            return in_array($code, $codes, true);
        }

        return null !== $status && in_array($status, $statuses, true);
    }

    private function responseOf(\Throwable $error): ?ResponseInterface
    {
        return match (true) {
            $error instanceof WebserviceException, $error instanceof MalformedResponseException => $error->getResponse(),
            default => null,
        };
    }
}
