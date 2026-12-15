<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\AuthenticationFailedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\DefinitiveRefusalException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ServiceUnavailableException;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnknownApiErrorException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\DisplayText;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer\RefusalTextClassifier;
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
 * (a business rejection). A few codes are definitive refusals of one operation (ADR-0021): the API raises
 * them before storing anything, so a mutating call refused with one of them needs no reconciliation. An
 * HTTP status other than 200 wins over the body because the API itself always answers 200; 429 at the
 * HTTP level is treated as a rate limit. The rule covers a success envelope too: SdkCallExecutor asks
 * mapResponseStatus() after every call the SDK accepted (API-04).
 *
 * API text is dropped for every operation but `create_order` (ADR-0029): there the cleaned, bounded `response` text
 * is attached to the exception (attachApiText(), never part of the message or a log) and, when it is exactly one
 * of the allow-listed address refusals raised before anything is saved (RefusalTextClassifier), the refusal carries
 * its reason and proves nothing was applied. Any other no-code text, carrier refusals included, stays uncertain.
 * K4 phase 1 (api-docs 1.19.0; the address refusal confirmed on the test API, 2026-12-13): the same address refusals
 * arrive as VALIDATION_ERROR (26) with address-only `validation_errors`; the reason is set only when the text matches a template AND every key agrees with it
 * (addressRefusalReason()). CARRIER_ERROR (42) and ORDER_OUTCOME_UNKNOWN (43) need no mapping: unknown codes end as
 * UnknownApiErrorException, which keeps the code and stays uncertain.
 * ADDITIONAL_SERVICE_UNAVAILABLE (23, weekend delivery) is a definitive refusal with a reason on create_order only,
 * recognised by error_code only: the API raises it while building the order, before the save (verified from the API
 * code on 1.18.0 and 1.19.0, 2026-12-13). A bare status_code 23 without the symbol stays uncertain.
 * K4 phase 2 (api-docs 1.19.0; 45 confirmed on the test API on 2026-12-13, the others from api-docs and the API owner,
 * per-code status in docs/api-contracts.md, section 6.5): the create_order codes 44-48 and FORBIDDEN are definitive
 * refusals with a reason (CREATE_ORDER_REFUSAL_REASONS), recognised by error_code only. A code-less envelope stays uncertain even
 * though 1.19.0 guarantees it was not saved: the plugin cannot tell which API version answers, and older versions sent
 * carrier errors and failures after the save as code-less text.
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

    /**
     * Error codes that the API raises before storing anything, per operation (ADR-0021). Recognised by code only:
     * the contract says the status code may be missing, and its numbers mean nothing without the code.
     *
     * `save_bank_account` checks everything before it writes (API answer A2): PIN, number, statement and two-factor
     * code. This branch is tested before the validation one, so its PARAMETER_INVALID is a definitive refusal too.
     * The two-factor register and resend refusals are raised before a code is sent. An unlisted code stays Unknown.
     *
     * @var array<string, list<string>>
     */
    private const DEFINITIVE_REFUSAL_CODES = [
        'create_order' => [
            'BANK_ACCOUNT_NOT_VERIFIED', 'BANK_ACCOUNT_REQUIRED', 'ADDITIONAL_SERVICE_UNAVAILABLE',
            'INSUFFICIENT_FUNDS', 'CARRIER_UNAVAILABLE', 'ORDER_VALUATION_FAILED', 'MULTI_PICKUP_UNAVAILABLE', 'COD_REQUIRED', 'FORBIDDEN',
        ],
        'save_bank_account' => [
            'FORBIDDEN', 'PIN_ATTEMPTS_EXCEEDED', 'PIN_VERIFICATION_BUSY', 'PARAMETER_INVALID',
            'BANK_ACCOUNT_OWNERSHIP_STATEMENT_REQUIRED', 'TWO_FACTOR_CODE_REQUIRED', 'TWO_FACTOR_INVALID_CODE', 'TWO_FACTOR_CODE_EXPIRED',
        ],
        'two_factor_token_register' => self::TWO_FACTOR_SEND_REFUSALS,
        'two_factor_token_resend' => self::TWO_FACTOR_SEND_REFUSALS,
    ];

    /**
     * Codes of create_order with their reason (ADR-0029): ADDITIONAL_SERVICE_UNAVAILABLE (23, verified on API 1.18.0
     * and 1.19.0) and the K4 phase 2 codes. Each is raised before the order is saved, money is taken or dispatch
     * starts; FORBIDDEN on every path too (API owner, 2026-12-13). The reason is set per operation because FORBIDDEN
     * means a wrong PIN on save_bank_account.
     */
    private const CREATE_ORDER_REFUSAL_REASONS = [
        'ADDITIONAL_SERVICE_UNAVAILABLE' => RefusalReason::AdditionalServiceUnavailable,
        'INSUFFICIENT_FUNDS' => RefusalReason::InsufficientFunds,
        'CARRIER_UNAVAILABLE' => RefusalReason::CarrierUnavailable,
        'ORDER_VALUATION_FAILED' => RefusalReason::OrderValuationFailed,
        'MULTI_PICKUP_UNAVAILABLE' => RefusalReason::MultiPickupUnavailable,
        'COD_REQUIRED' => RefusalReason::CodRequired,
        'FORBIDDEN' => RefusalReason::AccountBlocked,
    ];

    private const TWO_FACTOR_SEND_REFUSALS = [
        'TWO_FACTOR_MAX_TOKENS_EXCEEDED', 'TWO_FACTOR_NO_VALID_SMS_PHONE_NUMBER_EXCEPTION',
        'TWO_FACTOR_CANNOT_SEND_SMS_MESSAGE_TEMPORARY', 'TWO_FACTOR_ALREADY_SENT',
    ];

    /** Top-level field of a refusal envelope listing the unverified accounts (API 1.18.0); the SDK drops it. */
    private const UNVERIFIED_ACCOUNTS_FIELD = 'unverified_bank_accounts';

    /** A refusal envelope is small; a deeper body is not one and is not walked. */
    private const ENVELOPE_JSON_DEPTH = 8;

    public function __construct(
        private readonly WireValueSanitizer $sanitizer = new WireValueSanitizer(),
        private readonly RefusalTextClassifier $refusalClassifier = new RefusalTextClassifier(),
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
        $statusFailure = null !== $response ? $this->mapResponseStatus($response, $operation, $requestSent, $correlationId) : null;
        if (null !== $statusFailure) {
            return $statusFailure;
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

    /**
     * Applies the "HTTP status other than 200 wins over the body" rule to one response, whatever its body said.
     *
     * Used by map() for failed calls and by SdkCallExecutor for calls the SDK accepted, because the SDK decides
     * success from the envelope alone. Any status but 200 is an infrastructure answer the API never gives (contract,
     * section 3), so its body is not trusted: 429 is a rate limit, anything else (2xx included) a transport failure.
     *
     * @param ResponseInterface $response      the HTTP response of the call
     * @param ApiOperation      $operation     the call the response belongs to
     * @param bool              $requestSent   whether the HTTP client dispatched the request
     * @param string            $correlationId id shared with the log record
     *
     * @return PolkurierApiException|null the failure to raise, or null when the status is 200
     */
    public function mapResponseStatus(ResponseInterface $response, ApiOperation $operation, bool $requestSent, string $correlationId): ?PolkurierApiException
    {
        $status = $response->getStatusCode();
        if (200 === $status) {
            return null;
        }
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
        $exception = $this->classifyEnvelope($error, $operation, $requestSent, $correlationId);
        if (ApiOperation::CreateOrder === $operation) {
            $text = DisplayText::plainText($error->getErrorMessage()->response);
            if (null !== $text) {
                $exception->attachApiText($text);
            }
        }

        return $exception;
    }

    private function classifyEnvelope(WebserviceException $error, ApiOperation $operation, bool $requestSent, string $correlationId): PolkurierApiException
    {
        $envelope = $error->getErrorMessage();
        $code = $this->sanitizer->errorCode($envelope->errorCode);
        $status = $this->sanitizer->statusCode($envelope->statusCode);

        if (self::RATE_LIMIT_CODE === $code || (null === $code && self::RATE_LIMIT_STATUS === $status)) {
            return new RateLimitedException($operation, $requestSent, $correlationId, $code, $status, self::REMOTE_BLOCK_SECONDS);
        }
        if (null !== $code && in_array($code, self::DEFINITIVE_REFUSAL_CODES[$operation->value] ?? [], true)) {
            return new DefinitiveRefusalException(
                $operation,
                $requestSent,
                $correlationId,
                $code,
                $status,
                $this->sanitizer->bankAccountMasks($this->envelopeField($error->getResponse(), self::UNVERIFIED_ACCOUNTS_FIELD)),
                ApiOperation::CreateOrder === $operation ? (self::CREATE_ORDER_REFUSAL_REASONS[$code] ?? null) : null,
            );
        }
        if ($this->matches($code, $status, self::AUTHENTICATION_CODES, self::AUTHENTICATION_STATUSES)) {
            return new AuthenticationFailedException($operation, $requestSent, $correlationId, $code, $status);
        }
        if ($this->matches($code, $status, self::VALIDATION_CODES, self::VALIDATION_STATUSES)) {
            $rawKeys = array_keys($envelope->validationErrors ?? []);

            return new ValidationFailedException(
                $operation,
                $requestSent,
                $correlationId,
                $code,
                $status,
                $this->sanitizer->fieldPaths($rawKeys),
                $this->addressRefusalReason($operation, $code, $envelope->response, $rawKeys),
            );
        }
        if ($this->matches($code, $status, self::UNAVAILABLE_CODES, self::UNAVAILABLE_STATUSES)) {
            return new ServiceUnavailableException($operation, $requestSent, $correlationId, $code, $status);
        }
        if (null === $envelope->errorCode && null === $envelope->statusCode) {
            $match = $this->refusalClassifier->classify($operation, DisplayText::plainText($envelope->response) ?? '');

            return new BusinessRejectionException(
                $operation,
                $requestSent,
                $correlationId,
                reason: $match?->reason,
                provenNotStored: $match?->provenNotStored ?? false,
                reasonParameters: $match->parameters ?? [],
            );
        }

        return new UnknownApiErrorException($operation, $requestSent, $correlationId, $code, $status);
    }

    /**
     * The reason of a K4 address refusal (ADR-0029; confirmed on the test API 1.19.0, 2026-12-13), or null.
     *
     * Requires create_order, the exact code VALIDATION_ERROR (not PARAMETER_INVALID, not a status-only match), a
     * `response` that is exactly an allow-listed address template and `validation_errors` holding nothing but address
     * keys whose suffix agrees with the template (postcode text with `.postcode` keys only, city text with `.city`
     * keys only). The text may describe another error than the keys (customs form messages come first and the keys
     * are only the address fields found so far), so any disagreement yields no reason and the field list stands alone.
     *
     * @param list<int|string> $rawKeys the unsanitized keys of `validation_errors`
     */
    private function addressRefusalReason(ApiOperation $operation, ?string $code, string $response, array $rawKeys): ?RefusalReason
    {
        if (ApiOperation::CreateOrder !== $operation || ValidationFailedException::NOTHING_STORED_ERROR_CODE !== $code || [] === $rawKeys) {
            return null;
        }
        $reason = $this->refusalClassifier->classify($operation, DisplayText::plainText($response) ?? '')?->reason;
        if (null === $reason) {
            return null;
        }
        $suffix = RefusalReason::PostcodeUnknown === $reason ? '.postcode' : '.city';
        foreach ($rawKeys as $key) {
            if (!is_string($key) || !in_array($key, ['sender' . $suffix, 'recipient' . $suffix], true)) {
                return null;
            }
        }

        return $reason;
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

    /**
     * One top-level field of the raw error envelope, for fields the SDK error message does not carry.
     *
     * The value is returned raw and must go through the sanitizer; an unreadable or malformed body yields null.
     */
    private function envelopeField(ResponseInterface $response, string $field): mixed
    {
        try {
            $body = $response->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $envelope = json_decode($body->getContents(), true, self::ENVELOPE_JSON_DEPTH);
        } catch (\Throwable) {
            return null;
        }

        return is_array($envelope) ? ($envelope[$field] ?? null) : null;
    }

    private function responseOf(\Throwable $error): ?ResponseInterface
    {
        return match (true) {
            $error instanceof WebserviceException, $error instanceof MalformedResponseException => $error->getResponse(),
            default => null,
        };
    }
}
