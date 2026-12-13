<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

use Polkurier\SyliusPlugin\Application\Api\ApiErrorCategory;
use Polkurier\SyliusPlugin\Application\Api\CorrelationId;
use Polkurier\SyliusPlugin\Application\Api\Exception\BusinessRejectionException;
use Polkurier\SyliusPlugin\Application\Api\Exception\PolkurierApiException;
use Polkurier\SyliusPlugin\Application\Api\Exception\RateLimitedException;
use Polkurier\SyliusPlugin\Application\Api\Exception\UnsupportedLabelFormatException;
use Polkurier\SyliusPlugin\Application\Cancellation\RecordedProfile;
use Polkurier\SyliusPlugin\Application\Cancellation\RecordedProfileGuard;
use Polkurier\SyliusPlugin\Application\Port\ApiProfileProvider;
use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;
use Polkurier\SyliusPlugin\Application\Port\ShipmentLabelStore;
use Polkurier\SyliusPlugin\Application\Port\ShipmentSubmissionStore;
use Polkurier\SyliusPlugin\Application\Submission\AttemptFailure;
use Polkurier\SyliusPlugin\Application\Submission\AttemptResult;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Application\Submission\SubmissionConflictException;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Use case behind the bulk "combined labels" action (ADR-0028 K14-K16, invariants 5 and 6): one merged PDF for several
 * created Polkurier orders of one account, fetched with one `get_label` call.
 *
 * Lives in the Application layer between the bulk admin POST action and the LabelBundleProvider port, and applies the
 * guards of FetchLabel to every selected order. Order of work: the selection limit (`bulk.max_shipments`) and
 * duplicates; FetchLabel's non-blocking label lock of every shipment involved (any busy shipment refuses the bundle);
 * every order read through ShipmentSubmissionStore::lookupOrder() (live `created` with an order number, at least one
 * waybill and no Polkurier status `A`; detached orders count, K15); the profile of each order's create attempt
 * (RecordedProfileGuard with the order's channel); one account for all of them; one call; one `get_label` audit row
 * per order with the shared correlation id (K16: `fetched` means "asked for in the bundle"); the report.
 *
 * The plugin never drops an order silently: one failing order refuses the whole bundle and the report names the
 * shipments at fault. The service may still skip a number on its side, so the report carries the expected order
 * and parcel counts. Nothing is retried. The file is never stored; when any audit row cannot be written it is not
 * handed out. Logs (channel `polkurier`) carry ids, counts, sizes and categories; never the file, descriptions,
 * API texts or credentials.
 *
 * @phpstan-type LogContext array{correlation_id: string, environment: string|null, host: string|null, order_count: int, shipment_ids: list<int>, exception_class?: string}
 *
 * @internal
 */
final class FetchLabelBundle
{
    private readonly RecordedProfileGuard $guard;

    /**
     * @param bool $simulated    whether the transport is `mock`; an order created by another transport is not fetched
     * @param int  $maxShipments `bulk.max_shipments`: orders one combined label carries at most
     */
    public function __construct(
        ApiProfileProvider $profileProvider,
        private readonly LabelBundleProvider $labels,
        private readonly ShipmentSubmissionStore $submissions,
        private readonly ShipmentLabelStore $audit,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly bool $simulated,
        private readonly int $maxShipments,
    ) {
        $this->guard = new RecordedProfileGuard($profileProvider, $submissions, $simulated);
    }

    /**
     * Fetches the merged label of the selected orders and records the call for each of them.
     *
     * Never throws for API, transport or configuration failures: they are reported (and, after the call, recorded).
     * Only a failure of an audit write other than a conflict propagates, after the remaining rows were attempted and
     * a critical log line, and the file is not handed out.
     *
     * @param list<LabelBundleItem> $items       the orders selected on the page, each with its shipment and channel
     * @param int|null              $adminUserId Sylius admin who asked for the labels, recorded with every row
     *
     * @return FetchLabelBundleReport outcome, the merged PDF for Fetched, expected counts and the shipments at fault
     */
    public function __invoke(array $items, ?int $adminUserId): FetchLabelBundleReport
    {
        $shipmentIds = array_values(array_unique(array_map(static fn (LabelBundleItem $item): int => $item->shipmentId, $items)));
        $log = [
            'correlation_id' => CorrelationId::generate(),
            'environment' => null,
            'host' => null,
            'order_count' => \count($items),
            'shipment_ids' => $shipmentIds,
        ];

        if ([] === $items) {
            return $this->refused(LabelBundleRefusal::Empty, $log);
        }
        if (\count($items) > min($this->maxShipments, LabelBundleProvider::MAX_TARGETS)) {
            return $this->refused(LabelBundleRefusal::TooMany, $log);
        }
        $duplicates = self::duplicates(array_map(static fn (LabelBundleItem $item): string => $item->shipmentId . "\0" . $item->externalOrderId, $items), $items);
        if ([] !== $duplicates) {
            return $this->refused(LabelBundleRefusal::Duplicate, $log, $duplicates);
        }

        $locks = [];

        try {
            sort($shipmentIds);
            foreach ($shipmentIds as $shipmentId) {
                $lock = $this->lockFactory->createLock(FetchLabel::LOCK_PREFIX . $shipmentId, FetchLabel::LOCK_TTL_SECONDS);
                if (!$lock->acquire(false)) {
                    return $this->refused(LabelBundleRefusal::Busy, $log, [$shipmentId]);
                }
                $locks[] = $lock;
            }

            return $this->guardedFetch($items, $adminUserId, $log);
        } finally {
            array_walk($locks, static fn (LockInterface $lock) => $lock->release());
        }
    }

    /**
     * Reads and checks every order, resolves the one account, then calls.
     *
     * @param non-empty-list<LabelBundleItem> $items
     * @param LogContext                      $log
     */
    private function guardedFetch(array $items, ?int $adminUserId, array $log): FetchLabelBundleReport
    {
        $now = $this->clock->now();

        /** @var list<array{item: LabelBundleItem, record: ShipmentRecord, target: LabelTarget}> $selected */
        $selected = [];
        $notEligible = [];
        foreach ($items as $item) {
            $record = $this->submissions->lookupOrder($item->shipmentId, $item->externalOrderId);
            $target = null === $record ? null : self::eligibleTarget($record, $now);
            if (null === $record || null === $target) {
                $notEligible[] = $item->shipmentId;

                continue;
            }
            $selected[] = ['item' => $item, 'record' => $record, 'target' => $target];
        }
        if ([] !== $notEligible || [] === $selected) {
            return $this->refused(LabelBundleRefusal::NotEligible, $log, array_values(array_unique($notEligible)));
        }

        $duplicateNumbers = self::duplicates(array_map(static fn (array $row): string => $row['target']->orderNumber, $selected), array_column($selected, 'item'));
        if ([] !== $duplicateNumbers) {
            return $this->refused(LabelBundleRefusal::Duplicate, $log, $duplicateNumbers);
        }

        $environment = $selected[0]['record']->environment;
        $log['environment'] = $environment->value;

        /** @var list<RecordedProfile> $profiles */
        $profiles = [];
        $mismatched = [];
        foreach ($selected as $row) {
            $recorded = $this->guard->profileFor($row['record'], $row['item']->channelCode);
            if (null === $recorded) {
                // Without the create attempt's host and account the call could fetch another account's label.
                $mismatched[] = $row['item']->shipmentId;

                continue;
            }
            $profiles[] = $recorded;
        }
        if ([] !== $mismatched || [] === $profiles) {
            return $this->report(new FetchLabelBundleReport(
                LabelBundleOutcome::Failed,
                $log['correlation_id'],
                failure: new AttemptFailure(ApiErrorCategory::Configuration),
                environment: $environment,
                simulated: $this->simulated,
                refusedShipmentIds: array_values(array_unique($mismatched)),
            ), $log);
        }

        $account = self::accountOf($profiles[0], $selected[0]['record']);
        $foreign = [];
        foreach ($selected as $index => $row) {
            if (!hash_equals($account, self::accountOf($profiles[$index], $row['record']))) {
                $foreign[] = $row['item']->shipmentId;
            }
        }
        if ([] !== $foreign) {
            return $this->refused(LabelBundleRefusal::MixedAccounts, $log, array_values(array_unique($foreign)));
        }
        $log['host'] = $profiles[0]->host;

        return $this->fetch($selected, $profiles, $adminUserId, $now, $log);
    }

    /**
     * Calls get_label once for all orders, records one row per order and reports the bundle.
     *
     * @param non-empty-list<array{item: LabelBundleItem, record: ShipmentRecord, target: LabelTarget}> $selected
     * @param non-empty-list<RecordedProfile>                                                          $profiles one per selected order, all of one account
     * @param LogContext                                                                               $log
     */
    private function fetch(array $selected, array $profiles, ?int $adminUserId, \DateTimeImmutable $startedAt, array $log): FetchLabelBundleReport
    {
        $document = null;
        $failure = null;
        $retryAfter = null;
        $environment = $selected[0]['record']->environment;
        $parcels = array_sum(array_map(static fn (array $row): int => \count($row['record']->waybills), $selected));

        try {
            $document = $this->labels->fetchMany($profiles[0]->profile, array_column($selected, 'target'), $log['correlation_id']);
            $result = AttemptResult::Fetched;
        } catch (UnsupportedLabelFormatException $exception) {
            $result = AttemptResult::UnsupportedFormat;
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
        $finishedAt = $this->clock->now();
        $conflicts = [];
        $unrecorded = [];
        $storageFailure = null;
        foreach ($selected as $index => $row) {
            $attempt = new LabelFetchAttempt(
                $result,
                $row['record']->environment,
                $profiles[$index]->host,
                $profiles[$index]->accountKey,
                $log['correlation_id'],
                $failure,
                $simulated,
                $adminUserId,
                $startedAt,
                $finishedAt,
            );

            try {
                $this->audit->recordLabelFetch($row['record']->shipmentId, $row['record']->externalOrderId, $attempt);
            } catch (SubmissionConflictException) {
                $conflicts[] = $row['record']->shipmentId;
            } catch (\Throwable $exception) {
                // Keep writing the other rows: each order's call must stay traceable. The file is not handed out.
                $storageFailure ??= $exception;
                $unrecorded[] = $row['record']->shipmentId;
            }
        }

        if (null !== $storageFailure) {
            // Ids only: a storage exception's message may quote the bound values.
            $this->logger->critical('Polkurier combined label fetch could not be recorded.', $log + [
                'result' => $result->value,
                'unrecorded_shipment_ids' => $unrecorded,
                'exception' => get_debug_type($storageFailure),
            ]);

            throw $storageFailure;
        }
        if ([] !== $conflicts) {
            return $this->refused(LabelBundleRefusal::Conflict, $log, array_values(array_unique($conflicts)));
        }

        $outcome = match ($result) {
            AttemptResult::Fetched => LabelBundleOutcome::Fetched,
            AttemptResult::UnsupportedFormat => LabelBundleOutcome::UnsupportedFormat,
            AttemptResult::Unavailable => LabelBundleOutcome::Unavailable,
            default => LabelBundleOutcome::Failed,
        };

        return $this->report(new FetchLabelBundleReport(
            $outcome,
            $log['correlation_id'],
            failure: $failure,
            document: $document,
            environment: $environment,
            simulated: $simulated,
            orderCount: \count($selected),
            parcelCount: $parcels,
            retryAfterSeconds: $retryAfter,
        ), $log);
    }

    /**
     * What to fetch for an order that may join the bundle, or null when it may not: a live `created` order with an
     * order number of a valid shape, at least one waybill (the service skips an order without one) and no Polkurier
     * status `A` (cancelled on the service side). The description is read by the mock transport only.
     */
    private static function eligibleTarget(ShipmentRecord $record, \DateTimeImmutable $now): ?LabelTarget
    {
        if (ShipmentRecord::STATE_CREATED !== $record->effectiveState($now) ||
            null === $record->orderNumber ||
            [] === $record->waybills ||
            PolkurierOrderStatus::Cancelled === $record->status->status()) {
            return null;
        }

        $description = $record->requestSnapshot['description'] ?? '';

        try {
            return new LabelTarget($record->orderNumber, \is_string($description) ? $description : '');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** One value per Polkurier account: environment, host and account fingerprint of the recorded profile. */
    private static function accountOf(RecordedProfile $profile, ShipmentRecord $record): string
    {
        return $record->environment->value . "\0" . $profile->host . "\0" . $profile->accountKey;
    }

    /**
     * Shipment ids of the items whose key was already seen.
     *
     * @param list<string>          $keys  one key per item, in the same order
     * @param list<LabelBundleItem> $items
     *
     * @return list<int>
     */
    private static function duplicates(array $keys, array $items): array
    {
        $seen = [];
        $duplicates = [];
        foreach ($keys as $index => $key) {
            if (isset($seen[$key])) {
                $duplicates[] = $items[$index]->shipmentId;
            }
            $seen[$key] = true;
        }

        return array_values(array_unique($duplicates));
    }

    /**
     * @param LogContext $log
     * @param list<int>  $shipmentIds shipments at fault
     */
    private function refused(LabelBundleRefusal $refusal, array $log, array $shipmentIds = []): FetchLabelBundleReport
    {
        $environment = null === $log['environment'] ? null : ApiEnvironment::from($log['environment']);

        return $this->report(FetchLabelBundleReport::refused($refusal, $log['correlation_id'], $shipmentIds, $environment), $log);
    }

    /**
     * Logs the report (info for Fetched and refusals, warning otherwise) and returns it.
     *
     * @param LogContext $log
     */
    private function report(FetchLabelBundleReport $report, array $log): FetchLabelBundleReport
    {
        $context = $log + [
            'outcome' => $report->outcome->value,
            'refusal' => $report->refusal?->value,
            'category' => $report->failure?->category->value,
            'api_error_code' => $report->failure?->apiErrorCode,
            'api_status_code' => $report->failure?->apiStatusCode,
            'simulated' => $report->simulated,
            'expected_orders' => $report->orderCount,
            'expected_parcels' => $report->parcelCount,
            'refused_shipment_ids' => $report->refusedShipmentIds,
            'size' => $report->document?->size(),
        ];

        match ($report->outcome) {
            LabelBundleOutcome::Fetched => $this->logger->info('Polkurier combined label handed out.', $context),
            LabelBundleOutcome::Refused => $this->logger->info('Polkurier combined label request refused.', $context),
            default => $this->logger->warning('Polkurier combined label request failed.', $context),
        };

        return $report;
    }
}
