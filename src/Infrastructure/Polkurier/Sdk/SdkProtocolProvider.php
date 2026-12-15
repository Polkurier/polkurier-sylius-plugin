<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sdk;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\Exception\TransportException;
use Polkurier\SyliusPlugin\Application\Port\ProtocolBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\ProtocolProvider;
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
 * ProtocolProvider and ProtocolBundleProvider of the `http` transport: one `get_protocol` call for one order number
 * (R7b, ADR-0033) or for the checked numbers of a combined protocol (R7b-P2).
 *
 * Sits in the infrastructure layer behind the ports and is used by the fetch-protocol use cases. The call goes through
 * SdkDocumentFetcher and SdkCallExecutor exactly once (host allowlist, shared guard, sanitized error taxonomy) and is
 * never retried. `orderno` is always an array and the service takes no `file_format`. The file is untrusted: an empty,
 * missing, oversized or non-PDF file is a malformed response, and a service refusal (unknown, cancelled order, no
 * waybill) is a business rejection. Logs carry the correlation id, operation, host, environment and size only; the
 * description of the target is never sent.
 *
 * @internal
 */
final class SdkProtocolProvider implements ProtocolProvider, ProtocolBundleProvider
{
    private readonly SdkDocumentFetcher $fetcher;

    /**
     * @param SdkCallExecutor $executor the shared executor of the plugin's SDK calls
     * @param LoggerInterface $logger   the `polkurier` channel
     * @param int             $maxBytes upper bound for the decoded file; lowered only by tests
     */
    public function __construct(
        SdkCallExecutor $executor,
        LoggerInterface $logger = new NullLogger(),
        int $maxBytes = LabelDocument::MAX_BYTES,
    ) {
        $this->fetcher = new SdkDocumentFetcher($executor, $logger, $maxBytes);
    }

    /**
     * @throws TransportException MalformedResponse for an empty, oversized or non-PDF file
     */
    public function fetch(ApiProfile $profile, LabelTarget $target, string $correlationId): LabelDocument
    {
        return $this->call($profile, [$target->orderNumber], $correlationId, []);
    }

    /**
     * @throws TransportException MalformedResponse for an empty, oversized or non-PDF file
     */
    public function fetchMany(ApiProfile $profile, array $targets, string $correlationId): LabelDocument
    {
        $numbers = LabelBundleTargets::orderNumbers($targets, 'combined protocol', ProtocolBundleProvider::MAX_TARGETS);

        return $this->call($profile, $numbers, $correlationId, ['order_count' => \count($numbers)]);
    }

    /**
     * Sends one get_protocol for the numbers and checks the file: non-empty, within the limit and a PDF.
     *
     * @param non-empty-list<string> $orderNumbers validated order numbers
     * @param array<string, int>     $extraContext additional log context (the number count of a combined protocol)
     *
     * @throws TransportException MalformedResponse for an empty, oversized or non-PDF file
     */
    private function call(ApiProfile $profile, array $orderNumbers, string $correlationId, array $extraContext): LabelDocument
    {
        return new LabelDocument($this->fetcher->fetch(
            $profile,
            ApiOperation::GetProtocol,
            static fn (PolkurierWebservice $webservice): DocumentMessage => $webservice->orders()->getProtocol(new GetDocumentMessage($orderNumbers)),
            $correlationId,
            'Polkurier protocol fetched.',
            $extraContext,
        ));
    }
}
