<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\DefinitiveRefusalException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\ValidationFailedException;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * The safe, structured part of a failed attempt that may be stored and shown (R6).
 *
 * Only the error taxonomy is kept: category, the API's error and status codes, the paths of the fields
 * the API rejected and the two flags that decide the shipment's state. API texts, SDK messages and
 * request or response bodies are never part of it, because they can carry the recipient's data. The masked
 * accounts of a bank-account refusal travel to the admin message only: the attempt row has no column for them.
 *
 * ADR-0029 adds the recognised refusal reason (a code, stored with the attempt) and the cleaned API text of a
 * create_order refusal, which is stored only on the shipment row next to the frozen request, never with the attempt.
 *
 * @internal
 */
final class AttemptFailure
{
    public const MAX_FIELD_PATHS = 20;

    /**
     * @param ApiErrorCategory $category           taxonomy category of the failure
     * @param string|null      $apiErrorCode       sanitized `error_code` of the API, if any
     * @param int|null         $apiStatusCode      sanitized `status_code` of the API, if any
     * @param list<string>     $fieldPaths         sanitized paths of rejected fields (at most MAX_FIELD_PATHS)
     * @param bool             $requestSent        whether the request left the plugin
     * @param bool             $mayHaveBeenApplied whether the order may exist despite the failure
     * @param list<string>     $accountMasks       masked bank accounts the API refused (ADR-0021); shown once, never stored
     * @param RefusalReason|null $refusalReason    recognised reason of the refusal (ADR-0029), stored with the attempt
     * @param string|null      $refusalText        cleaned API text of the refusal (ADR-0029), stored on the shipment row only
     */
    public function __construct(
        public readonly ApiErrorCategory $category,
        public readonly ?string $apiErrorCode = null,
        public readonly ?int $apiStatusCode = null,
        public readonly array $fieldPaths = [],
        public readonly bool $requestSent = false,
        public readonly bool $mayHaveBeenApplied = false,
        public readonly array $accountMasks = [],
        public readonly ?RefusalReason $refusalReason = null,
        public readonly ?string $refusalText = null,
    ) {
    }

    /**
     * Keeps the safe fields of an API exception; the exception's message is ignored.
     */
    public static function fromException(PolkurierApiException $exception): self
    {
        return new self(
            $exception->getCategory(),
            $exception->getApiErrorCode(),
            $exception->getApiStatusCode(),
            $exception instanceof ValidationFailedException
                ? array_slice(array_values($exception->getFieldPaths()), 0, self::MAX_FIELD_PATHS)
                : [],
            $exception->isRequestSent(),
            $exception->mayHaveBeenApplied(),
            $exception instanceof DefinitiveRefusalException ? $exception->getAccountMasks() : [],
            $exception instanceof BusinessRejectionException || $exception instanceof ValidationFailedException || $exception instanceof DefinitiveRefusalException ? $exception->getReason() : null,
            $exception->getApiText(),
        );
    }

    /**
     * The same failure with other rejected field paths (ADR-0029: the paths a recognised refusal points at).
     *
     * @param list<string> $fieldPaths paths to keep instead of the current ones; cut to MAX_FIELD_PATHS
     */
    public function withFieldPaths(array $fieldPaths): self
    {
        return new self(
            $this->category,
            $this->apiErrorCode,
            $this->apiStatusCode,
            array_slice($fieldPaths, 0, self::MAX_FIELD_PATHS),
            $this->requestSent,
            $this->mayHaveBeenApplied,
            $this->accountMasks,
            $this->refusalReason,
            $this->refusalText,
        );
    }

    /**
     * A failure found before anything was sent (local validation of the request or the SDK message).
     */
    public static function localValidation(): self
    {
        return new self(ApiErrorCategory::Validation);
    }
}
