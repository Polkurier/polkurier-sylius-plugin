<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\Result\LabelDocument;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Shipment\LockRelease;
use Polkurier\SyliusPlugin\Application\Shipment\ShipmentLocks;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfile;
use Polkurier\SyliusPlugin\Application\Submission\RecordedProfileGuard;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Shared engine behind the admin "download the label" and "download the protocol" actions (R7, ADR-0015; R7b, ADR-0033).
 *
 * Lives in the Application layer behind the thin facades FetchLabel and FetchProtocol, which only choose the
 * ShipmentDocumentKind and the port that fetches the file. Order of work: its own non-blocking lock per shipment and
 * kind (separate from the create/cancel lock and from each other: fetching a document changes nothing), the order
 * row addressed by the posted external_order_id (the slot's or a detached one; state `created` with an order number),
 * for a protocol also a waybill, the profile of the create attempt (RecordedProfileGuard: same host, account and
 * transport), one `get_label` or `get_protocol` call, one audit row of that operation, the report. Refusals and a
 * mismatching profile call and record nothing. Nothing is retried, although the call only reads: the admin retries.
 *
 * The document is never stored: the PDF travels in the report to the action and is dropped after the response. When
 * the audit row of a fetched document cannot be written the file is not handed out. Logs (channel `polkurier`) carry
 * ids, the order number, sizes and categories; never the file, the description, API texts or credentials.
 *
 * @phpstan-type LogContext array{channel: string, environment: string|null, host: string|null, correlation_id: string, shipment_id: int, external_order_id: string, document?: string, exception_class?: string}
 *
 * @internal
 */
final class ShipmentDocumentFetch
{
    private readonly RecordedProfileGuard $guard;

    /**
     * @param ShipmentDocumentKind                                  $kind      which document is fetched; selects the lock, the operation and the log texts
     * @param \Closure(ApiProfile, LabelTarget, string): LabelDocument $source    the port call of that kind (profile, target, correlation id)
     * @param bool                                                  $simulated whether the transport is `mock`; an order created by another transport is not fetched
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        private readonly ShipmentDocumentKind $kind,
        private readonly \Closure $source,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentLabelStore $audit,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
    ) {
        $this->guard = new RecordedProfileGuard($profileProvider, $submissions, $simulated);
    }

    /**
     * Fetches the document of the shipment's created order and records the call.
     *
     * Never throws for API, transport or configuration failures: they are reported (and, after a call, recorded).
     * An id that matches no live order of the shipment is Refused (NotCreated); an order that vanished before the call was recorded is Refused (Conflict). Only another failure of the audit
     * write propagates, after a critical log line, and the file is not handed out.
     *
     * @param int      $shipmentId            Sylius shipment id
     * @param string   $channelCode           channel of the order, whose profile for the recorded environment is used
     * @param string   $postedExternalOrderId external_order_id of the order whose document is wanted (the admin saw it on the page)
     * @param int|null $adminUserId           Sylius admin who asked for the document, recorded with the call
     *
     * @return LabelFetchReport outcome, the PDF for Fetched, sanitized failure and the order number
     */
    public function __invoke(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId): LabelFetchReport
    {
        $log = [
            'channel' => $channelCode,
            'environment' => null,
            'host' => null,
            'correlation_id' => CorrelationId::generate(),
            'shipment_id' => $shipmentId,
            'external_order_id' => $postedExternalOrderId,
        ];
        if (ShipmentDocumentKind::Protocol === $this->kind) {
            $log['document'] = $this->kind->value;
        }

        $lock = ShipmentDocumentKind::Protocol === $this->kind
            ? ShipmentLocks::protocol($this->lockFactory, $shipmentId)
            : ShipmentLocks::label($this->lockFactory, $shipmentId);
        if (!$lock->acquire(false)) {
            return $this->refused(LabelFetchRefusal::Busy, $log);
        }

        try {
            return $this->guardedFetch($shipmentId, $channelCode, $postedExternalOrderId, $adminUserId, $log);
        } finally {
            LockRelease::quietly($lock, $this->logger, $log['correlation_id'], $shipmentId);
        }
    }

    /**
     * @param LogContext $log
     */
    private function guardedFetch(int $shipmentId, string $channelCode, string $postedExternalOrderId, ?int $adminUserId, array $log): LabelFetchReport
    {
        $now = $this->clock->now();
        // The posted id selects the order: the slot's or a detached one (ADR-0024). Draft, cancelled, another
        // shipment's and unknown ids find no row.
        $record = $this->submissions->lookupOrder($shipmentId, $postedExternalOrderId);
        if (null === $record || ShipmentRecord::STATE_CREATED !== $record->effectiveState($now) || null === $record->orderNumber) {
            return $this->refused(LabelFetchRefusal::NotCreated, $log, $record);
        }
        $log['environment'] = $record->environment->value;
        if (ShipmentDocumentKind::Protocol === $this->kind && '' === ($record->waybills[0] ?? '')) {
            // The service generates a protocol only for an order with a waybill: nothing to ask for.
            return $this->refused(LabelFetchRefusal::NoWaybill, $log, $record);
        }

        $recorded = $this->guard->profileFor($record, $channelCode);
        $target = self::target($record->orderNumber, $record);
        if (null === $recorded || null === $target) {
            // Without the create attempt's host and account the call could fetch another account's label.
            return $this->report(
                new LabelFetchReport(LabelFetchOutcome::Failed, $log['correlation_id'], failure: new AttemptFailure(ApiErrorCategory::Configuration), environment: $record->environment, simulated: $this->simulated, orderNumber: $record->orderNumber, kind: $this->kind),
                $log,
            );
        }
        $log['host'] = $recorded->host;

        return $this->fetch($recorded, $target, $record, $adminUserId, $now, $log);
    }

    /**
     * Calls the document operation once, classifies the answer, records the call and reports it.
     *
     * @param LogContext $log
     */
    private function fetch(RecordedProfile $recorded, LabelTarget $target, ShipmentRecord $record, ?int $adminUserId, \DateTimeImmutable $startedAt, array $log): LabelFetchReport
    {
        $document = null;
        $failure = null;
        $retryAfter = null;

        try {
            $document = ($this->source)($recorded->profile, $target, $log['correlation_id']);
            $result = AttemptResult::Fetched;
        } catch (UnsupportedLabelFormatException $exception) {
            // Only a label has a format of its own; for a protocol the adapter reports a non-PDF as malformed.
            $result = ShipmentDocumentKind::Label === $this->kind ? AttemptResult::UnsupportedFormat : AttemptResult::Failed;
            $failure = AttemptFailure::fromException($exception);
        } catch (BusinessRejectionException $exception) {
            $result = AttemptResult::Unavailable;
            $failure = AttemptFailure::fromException($exception);
        } catch (PolkurierApiException $exception) {
            $result = AttemptResult::Failed;
            $failure = AttemptFailure::fromException($exception);
            $retryAfter = $exception instanceof RateLimitedException ? $exception->getRetryAfterSeconds() : null;
        } catch (\Throwable $exception) {
            $result = AttemptResult::Failed;
            $failure = new AttemptFailure(ApiErrorCategory::Unknown);
            // Class only: the message of a transport or SDK error may quote the request.
            $log['exception_class'] = get_debug_type($exception);
        }

        $simulated = $this->simulated || true === $document?->simulated;
        $attempt = new LabelFetchAttempt(
            $result,
            $record->environment,
            $recorded->host,
            $recorded->accountKey,
            $log['correlation_id'],
            $failure,
            $simulated,
            $adminUserId,
            $startedAt,
            $this->clock->now(),
            $this->kind->attemptOperation(),
        );

        try {
            $this->audit->recordLabelFetch($record->shipmentId, $record->externalOrderId, $attempt);
        } catch (SubmissionConflictException) {
            return $this->refused(LabelFetchRefusal::Conflict, $log, $record);
        } catch (\Throwable $exception) {
            // Ids only: a storage exception's message may quote the bound values. The file is not handed out.
            $this->logger->critical("Polkurier {$this->kind->value} fetch could not be recorded.", $log + [
                'result' => $result->value,
                'exception_class' => get_debug_type($exception),
            ]);

            throw $exception;
        }

        $outcome = match ($result) {
            AttemptResult::Fetched => LabelFetchOutcome::Fetched,
            AttemptResult::UnsupportedFormat => LabelFetchOutcome::UnsupportedFormat,
            AttemptResult::Unavailable => LabelFetchOutcome::Unavailable,
            default => LabelFetchOutcome::Failed,
        };

        return $this->report(new LabelFetchReport(
            $outcome,
            $log['correlation_id'],
            failure: $failure,
            document: $document,
            environment: $record->environment,
            simulated: $simulated,
            orderNumber: $record->orderNumber,
            retryAfterSeconds: $retryAfter,
            kind: $this->kind,
        ), $log);
    }

    /**
     * What to fetch: the recorded order number (null when it no longer has a valid shape) and the frozen description
     * of the create attempt, read only by the mock transport for its markers.
     */
    private static function target(string $orderNumber, ShipmentRecord $record): ?LabelTarget
    {
        $description = $record->requestSnapshot['description'] ?? '';

        try {
            return new LabelTarget($orderNumber, \is_string($description) ? $description : '');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param LogContext $log
     */
    private function refused(LabelFetchRefusal $refusal, array $log, ?ShipmentRecord $record = null): LabelFetchReport
    {
        return $this->report(LabelFetchReport::refused($refusal, $log['correlation_id'], $record?->environment, $this->kind), $log);
    }

    /**
     * Logs the report (info for Fetched and refusals, warning otherwise) and returns it.
     *
     * @param LogContext $log
     */
    private function report(LabelFetchReport $report, array $log): LabelFetchReport
    {
        $context = $log + [
            'outcome' => $report->outcome->value,
            'refusal' => $report->refusal?->value,
            'category' => $report->failure?->category->value,
            'api_error_code' => $report->failure?->apiErrorCode,
            'api_status_code' => $report->failure?->apiStatusCode,
            'simulated' => $report->simulated,
            'order_number' => $report->orderNumber,
            'size' => $report->document?->size(),
        ];

        $noun = $this->kind->value;
        match ($report->outcome) {
            LabelFetchOutcome::Fetched => $this->logger->info("Polkurier {$noun} handed out.", $context),
            LabelFetchOutcome::Refused => $this->logger->info("Polkurier {$noun} request refused.", $context),
            default => $this->logger->warning("Polkurier {$noun} request failed.", $context),
        };

        return $report;
    }
}
