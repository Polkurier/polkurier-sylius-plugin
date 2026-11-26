<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api\Exception;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;

/**
 * No usable API envelope came back: network or TLS failure, timeout, unexpected HTTP status or an
 * unreadable body.
 *
 * For a mutating call that was sent the outcome is unknown; the caller must reconcile instead of
 * retrying (see {@see PolkurierApiException::mayHaveBeenApplied()}).
 *
 * @internal
 */
final class TransportException extends PolkurierApiException
{
    /**
     * @param TransportFailureKind $kind       which transport stage failed
     * @param int|null             $httpStatus HTTP status, when a response was received
     */
    public function __construct(
        ?ApiOperation $operation,
        bool $requestSent,
        string $correlationId,
        private readonly TransportFailureKind $kind,
        private readonly ?int $httpStatus = null,
    ) {
        parent::__construct($operation, $requestSent, $correlationId);
    }

    public function getCategory(): ApiErrorCategory
    {
        return ApiErrorCategory::Transport;
    }

    public function getKind(): TransportFailureKind
    {
        return $this->kind;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    protected function describeDetails(): array
    {
        $details = ['transport ' . $this->kind->value];
        if (null !== $this->httpStatus) {
            $details[] = 'http ' . $this->httpStatus;
        }

        return $details;
    }
}
