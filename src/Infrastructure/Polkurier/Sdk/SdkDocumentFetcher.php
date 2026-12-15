<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\Webservice\Dto\Response\Order\DocumentMessage;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;

/**
 * The call shared by the document adapters of the `http` transport (`get_label`, `get_protocol`): one SdkCallExecutor
 * round trip that returns the untrusted file bytes after the common checks (R7, R7b, ADR-0015, ADR-0033).
 *
 * Sits in the infrastructure layer between SdkLabelProvider / SdkProtocolProvider and SdkCallExecutor. It copies the
 * bytes and drops the SDK message (which also keeps the raw base64 response), treats an empty or oversized file as a
 * MalformedResponse, and leaves the policy for a file that is not a PDF to the caller: a closure builds the exception
 * (the label adapter refuses with the detected format), without one the file is a MalformedResponse. Logs carry the
 * correlation id, operation, host, environment and size only: never the bytes, a description or an API text.
 *
 * @internal
 */
final class SdkDocumentFetcher
{
    /**
     * @param SdkCallExecutor $executor the shared executor of the plugin's SDK calls
     * @param LoggerInterface $logger   the `polkurier` channel
     * @param int             $maxBytes upper bound for the decoded file; lowered only by tests
     */
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger,
        private readonly int $maxBytes = LabelDocument::MAX_BYTES,
    ) {
    }

    /**
     * Sends one request and returns the checked PDF bytes.
     *
     * @param \Closure(PolkurierWebservice): DocumentMessage                              $call         the SDK call
     * @param string                                                                      $successLog   info message once the file is accepted
     * @param array<string, int>                                                          $extraContext additional log context
     * @param (\Closure(string, array<string, mixed>, LoggerInterface): \Throwable)|null  $refuseNonPdf logs and builds the exception for a
     *                                                                                                   file that is not a PDF; null means a MalformedResponse
     *
     * @throws TransportException MalformedResponse for an empty, oversized or (without a closure) non-PDF file
     * @throws \Throwable         whatever $refuseNonPdf returns, and the sanitized failures of SdkCallExecutor
     */
    public function fetch(
        ApiProfile $profile,
        ApiOperation $operation,
        \Closure $call,
        string $correlationId,
        string $successLog,
        array $extraContext = [],
        ?\Closure $refuseNonPdf = null,
    ): string {
        $result = $this->executor->execute($profile, $operation, $call, $correlationId);
        // Copy the bytes and drop the SDK message at once: it also keeps the raw (base64) response.
        $bytes = $result->file;
        unset($result);

        $context = [
            'correlation_id' => $correlationId,
            'operation' => $operation->value,
            'host' => $profile->getHost(),
            'environment' => $profile->getEnvironment()->value,
            'size' => \strlen($bytes),
        ] + $extraContext;

        if ('' === $bytes || \strlen($bytes) > $this->maxBytes) {
            $this->logger->warning(sprintf('Polkurier %s response holds no usable file.', $operation->value), $context);

            throw new TransportException($operation, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        if (!str_starts_with($bytes, LabelDocument::PDF_SIGNATURE)) {
            if (null !== $refuseNonPdf) {
                throw $refuseNonPdf($bytes, $context, $this->logger);
            }
            $this->logger->warning(sprintf('Polkurier %s response is not a PDF.', $operation->value), $context);

            throw new TransportException($operation, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        $this->logger->info($successLog, $context);

        return $bytes;
    }
}
