<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;

/**
 * Base of every failure the Polkurier transport reports to the application layer.
 *
 * Carries only sanitized, structured data: the operation, the category, the API error code and
 * status code (when they match the documented shape), whether a request left the process and a
 * correlation id for the logs. The message is composed from these fields alone and there is never
 * a previous exception, so neither API texts (which may contain recipient data) nor SDK internals
 * can reach logs, flash messages or error pages.
 *
 * @internal
 */
abstract class PolkurierApiException extends \RuntimeException
{
    /**
     * @param ApiOperation|null $operation     call that failed; null when no call was attempted
     * @param bool              $requestSent   whether an HTTP request was dispatched
     * @param string            $correlationId id shared with the log record of this call
     * @param string|null       $apiErrorCode  sanitized `error_code` from the API envelope
     * @param int|null          $apiStatusCode `status_code` from the API envelope
     */
    public function __construct(
        private readonly ?ApiOperation $operation,
        private readonly bool $requestSent,
        private readonly string $correlationId,
        private readonly ?string $apiErrorCode = null,
        private readonly ?int $apiStatusCode = null,
    ) {
        parent::__construct($this->composeMessage());
    }

    abstract public function getCategory(): ApiErrorCategory;

    public function getOperation(): ?ApiOperation
    {
        return $this->operation;
    }

    public function isRequestSent(): bool
    {
        return $this->requestSent;
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }

    public function getApiErrorCode(): ?string
    {
        return $this->apiErrorCode;
    }

    public function getApiStatusCode(): ?int
    {
        return $this->apiStatusCode;
    }

    /**
     * Whether the failed call may nevertheless have changed state at Polkurier.
     *
     * True for a mutating operation whose request was sent, unless the failure proves nothing was
     * stored. Such calls must be reconciled (get_orders) before any retry.
     */
    public function mayHaveBeenApplied(): bool
    {
        return null !== $this->operation &&
            $this->operation->isMutating() &&
            $this->requestSent &&
            !$this->provesNothingWasApplied();
    }

    /** Translation key of the merchant-facing message. */
    public function getTranslationKey(): string
    {
        return $this->getCategory()->translationKey();
    }

    /**
     * Hook for categories that guarantee the API stored nothing despite receiving the request.
     */
    protected function provesNothingWasApplied(): bool
    {
        return false;
    }

    /**
     * @return list<string>
     */
    protected function describeDetails(): array
    {
        return [];
    }

    private function composeMessage(): string
    {
        $details = ['category ' . $this->getCategory()->value];
        if (null !== $this->apiErrorCode) {
            $details[] = 'code ' . $this->apiErrorCode;
        }
        if (null !== $this->apiStatusCode) {
            $details[] = 'status ' . $this->apiStatusCode;
        }
        array_push($details, ...$this->describeDetails());
        $details[] = 'request ' . ($this->requestSent ? 'sent' : 'not sent');
        $details[] = 'correlation ' . $this->correlationId;

        return sprintf(
            'Polkurier API call "%s" failed (%s).',
            $this->operation?->value ?? 'none',
            implode(', ', $details),
        );
    }
}
