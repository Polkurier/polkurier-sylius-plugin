<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Api\TransportFailureKind;
use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Infrastructure\Polkurier\LabelBundleTargets;
use Polkurier\Webservice\Dto\Request\Order\GetDocumentMessage;
use Polkurier\Webservice\Dto\Response\Order\DocumentMessage;
use Polkurier\Webservice\PolkurierWebservice;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * LabelProvider and LabelBundleProvider of the `http` transport: one `get_label` call for one order number (R7,
 * ADR-0015) or for several numbers of one account, answered with one merged PDF (ADR-0028 K14).
 *
 * Sits in the infrastructure layer behind both ports and is used by the fetch-label and fetch-label-bundle use cases.
 * Each call goes through SdkCallExecutor exactly once (host allowlist, shared guard, sanitized error taxonomy) without
 * `file_format` (the service honours it for one number only), and is never retried.
 *
 * The file is untrusted: the SDK decodes the base64 itself and turns an undecodable value into an empty string, so an
 * empty, missing or oversized file is a malformed response, and a file that does not start with `%PDF-` is refused as
 * an unsupported format (the service sends the carrier's account format, e.g. ZPL). Logs carry the correlation id,
 * operation, host, environment, size and recognised format only: never the bytes, the description or an API text.
 *
 * @internal
 */
final class SdkLabelProvider implements LabelProvider, LabelBundleProvider
{
    /**
     * @param SdkCallExecutor $executor the shared executor of the plugin's SDK calls
     * @param LoggerInterface $logger   the `polkurier` channel
     * @param int             $maxBytes upper bound for the decoded file; lowered only by tests
     */
    public function __construct(
        private readonly SdkCallExecutor $executor,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $maxBytes = LabelDocument::MAX_BYTES,
    ) {
    }

    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument
    {
        return $this->call($profile, [$target->orderNumber], $correlationId, []);
    }

    public function fetchMany(ApiProfile $profile, array $targets, string $correlationId): LabelDocument
    {
        $numbers = LabelBundleTargets::orderNumbers($targets);

        return $this->call($profile, $numbers, $correlationId, ['order_count' => \count($numbers)]);
    }

    /**
     * Sends one get_label for the numbers and checks the file: non-empty, within the limit and a PDF.
     *
     * @param non-empty-list<string> $orderNumbers  validated order numbers
     * @param array<string, int>     $extraContext  additional log context (the number count of a combined label)
     *
     * @throws TransportException               MalformedResponse for an empty or oversized file
     * @throws UnsupportedLabelFormatException  for a file that is not a PDF
     */
    private function call(ApiProfile $profile, array $orderNumbers, string $correlationId, array $extraContext): LabelDocument
    {
        $result = $this->executor->execute(
            $profile,
            ApiOperation::GetLabel,
            static fn (PolkurierWebservice $webservice): DocumentMessage => $webservice->orders()->getLabel(new GetDocumentMessage($orderNumbers)),
            $correlationId,
        );
        // Copy the bytes and drop the SDK message at once: it also keeps the raw (base64) response.
        $bytes = $result->file;
        unset($result);

        $context = [
            'correlation_id' => $correlationId,
            'operation' => ApiOperation::GetLabel->value,
            'host' => $profile->getHost(),
            'environment' => $profile->getEnvironment()->value,
            'size' => \strlen($bytes),
        ] + $extraContext;

        if ('' === $bytes || \strlen($bytes) > $this->maxBytes) {
            $this->logger->warning('Polkurier get_label response holds no usable file.', $context);

            throw new TransportException(ApiOperation::GetLabel, true, $correlationId, TransportFailureKind::MalformedResponse);
        }

        if (!str_starts_with($bytes, LabelDocument::PDF_SIGNATURE)) {
            $format = UnsupportedLabelFormatException::detect($bytes);
            $this->logger->warning('Polkurier get_label returned a label that is not a PDF.', $context + ['format' => $format]);

            throw new UnsupportedLabelFormatException($correlationId, $format);
        }

        $this->logger->info('Polkurier label fetched.', $context);

        return new LabelDocument($bytes);
    }
}
