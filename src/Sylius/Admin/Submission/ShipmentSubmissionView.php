<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Submission;

use Polkurier\SyliusPlugin\Application\Status\RefreshShipmentStatus;
use Polkurier\SyliusPlugin\Application\Submission\AttemptOperation;
use Polkurier\SyliusPlugin\Application\Submission\AttemptRecord;
use Polkurier\SyliusPlugin\Application\Submission\ShipmentRecord;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Shipment\PolkurierOrderStatus;

/**
 * Read model of a submitted Polkurier shipment for the admin templates (R6).
 *
 * Sits between the persistence read models (ShipmentRecord, AttemptRecord) and the Twig templates of the
 * submitted page and of the compact order-page block: it fixes the effective state at construction time
 * and flattens the frozen request snapshot into the few fields the page shows, so the templates never
 * index into raw arrays. Built by ShipmentDraftPageRenderer and ShipmentSubmissionRuntime. It holds only
 * what the store holds (no API texts, no credentials); the snapshot keeps the recipient in clear and the
 * bank account masked.
 *
 * @internal
 */
final class ShipmentSubmissionView
{
    /** Minimum gap between two get_orders checks of one shipment (E9); the same value as ReconcileShipment::MIN_INTERVAL_SECONDS. */
    private const MIN_CHECK_INTERVAL_SECONDS = 30;

    /** Sylius shipment holds the default waybill of this order. */
    public const TRACKING_SYNCED = 'synced';

    /** Sylius shipment has no tracking number yet; the admin may save the waybill there (R6 S4). */
    public const TRACKING_EMPTY = 'empty';

    /** Sylius shipment holds another number; the plugin never overwrites it (ADR-0013 F4). */
    public const TRACKING_DIFFERENT = 'different';

    /** The order has no waybill to save. */
    public const TRACKING_NO_WAYBILL = 'no_waybill';

    /** The order is simulated (mock); a mock number never goes to Sylius (ADR-0013 F7). */
    public const TRACKING_SIMULATED = 'simulated';

    /** Sylius shipment holds the waybill of another live order of the same shipment (ADR-0024 H10), not a foreign number. */
    public const TRACKING_OTHER_ORDER = 'other_order';

    /** Sylius shipment holds the waybill of a cancelled order of the same shipment; the plugin may replace it (ADR-0013 J1, J10). */
    public const TRACKING_STALE = 'stale';

    /**
     * @param ShipmentRecord      $record   active row of the shipment
     * @param list<AttemptRecord> $attempts attempt history, newest first; empty for the compact block
     * @param string              $state    effective state (ShipmentRecord::STATE_*), `submitting` aged into `unknown`
     * @param AttemptRecord|null  $lastCheck newest get_orders check of the unknown order (R6 S3) or of the unknown cancellation (R6b); null when none or not loaded
     * @param int                 $checkWaitSeconds seconds left until the next check is allowed (0 when it is allowed now)
     * @param int                 $statusRefreshWaitSeconds seconds left until the next manual status refresh is allowed (R8 S3; 0 when it is allowed now)
     */
    public function __construct(
        public readonly ShipmentRecord $record,
        public readonly array $attempts,
        public readonly string $state,
        public readonly ?AttemptRecord $lastCheck = null,
        public readonly int $checkWaitSeconds = 0,
        public readonly int $statusRefreshWaitSeconds = 0,
    ) {
    }

    /**
     * Builds the view with the effective state at the given moment.
     *
     * The waiting times count only the attempts of this order (its external_order_id): a shipment with several orders
     * (ADR-0024) shares one attempt history, and a check of another order does not delay this one.
     *
     * @param list<AttemptRecord> $attempts
     */
    public static function of(ShipmentRecord $record, array $attempts, \DateTimeImmutable $now, ?AttemptRecord $lastCheck = null): self
    {
        $state = $record->effectiveState($now);
        if (ShipmentRecord::STATE_CANCEL_UNKNOWN === $state && null !== $lastCheck && null !== $record->cancelRequestedAt &&
            ($lastCheck->finishedAt ?? $lastCheck->startedAt) < $record->cancelRequestedAt) {
            // A check made before the cancellation was requested says nothing about the cancellation (R6b).
            $lastCheck = null;
        }

        $wait = 0;
        if (null !== $lastCheck) {
            $last = ($lastCheck->finishedAt ?? $lastCheck->startedAt)->getTimestamp();
            $wait = max(0, $last + self::MIN_CHECK_INTERVAL_SECONDS - $now->getTimestamp());
        }
        if (ShipmentRecord::STATE_CANCEL_UNKNOWN === $state && !$record->simulated) {
            // G6: on the http transport the first check waits for the cancel_order attempt to settle; the mock has no delay.
            foreach ($attempts as $attempt) {
                if (AttemptOperation::CancelOrder === $attempt->operation && null !== $attempt->finishedAt && $attempt->externalOrderId === $record->externalOrderId) {
                    $wait = max($wait, $attempt->finishedAt->getTimestamp() + self::MIN_CHECK_INTERVAL_SECONDS - $now->getTimestamp());

                    break;
                }
            }
        }

        // Attempts are newest first, so the first status_sync one is the newest; no extra query (R8 S3, ADR-0016 Q5).
        $statusWait = 0;
        foreach ($attempts as $attempt) {
            if (AttemptOperation::StatusSync === $attempt->operation && $attempt->externalOrderId === $record->externalOrderId) {
                $statusWait = max(0, ($attempt->finishedAt ?? $attempt->startedAt)->getTimestamp() + RefreshShipmentStatus::MIN_INTERVAL_SECONDS - $now->getTimestamp());

                break;
            }
        }

        return new self($record, $attempts, $state, $lastCheck, $wait, $statusWait);
    }

    /**
     * First waybills of the given orders that could stand in the Sylius tracking code (ADR-0024 H10): non-simulated
     * orders with a waybill. For trackingState() of a shipment with several live orders.
     *
     * @param list<self> $views the shipment's other live orders
     *
     * @return list<string>
     */
    public static function trackedWaybillsOf(array $views): array
    {
        $waybills = [];
        foreach ($views as $view) {
            $waybill = $view->firstWaybill();
            if (!$view->record->simulated && null !== $waybill && '' !== trim($waybill)) {
                $waybills[] = $waybill;
            }
        }

        return $waybills;
    }

    /** Raw status code of the last known Polkurier status; null until the first check. Shown as text only. */
    public function statusCode(): ?string
    {
        return $this->record->status->code;
    }

    /** Whether the stored status code is one the plugin knows (a code of its own label), not unknown or missing. */
    public function statusKnown(): bool
    {
        return PolkurierOrderStatus::Unknown !== $this->record->status->status();
    }

    /** Tabler badge tone of the status: delivered green, cancelled red, returned or delivery problem orange, unknown secondary, the rest azure. */
    public function statusTone(): string
    {
        return match ($this->record->status->status()) {
            PolkurierOrderStatus::Delivered => 'bg-green-lt',
            PolkurierOrderStatus::Cancelled => 'bg-red-lt',
            PolkurierOrderStatus::Returned, PolkurierOrderStatus::Exception => 'bg-orange-lt',
            PolkurierOrderStatus::Unknown => 'bg-secondary-lt',
            default => 'bg-azure-lt',
        };
    }

    public function isCreated(): bool
    {
        return ShipmentRecord::STATE_CREATED === $this->state;
    }

    public function isUnknown(): bool
    {
        return ShipmentRecord::STATE_UNKNOWN === $this->state;
    }

    /** R6b: the cancellation was requested moments ago and its outcome is not recorded yet. */
    public function isCancelling(): bool
    {
        return ShipmentRecord::STATE_CANCELLING === $this->state;
    }

    /** R6b: the cancellation may have succeeded; a check or the admin's resolution decides. */
    public function isCancelUnknown(): bool
    {
        return ShipmentRecord::STATE_CANCEL_UNKNOWN === $this->state;
    }

    public function isSubmitting(): bool
    {
        return ShipmentRecord::STATE_SUBMITTING === $this->state;
    }

    /** Production orders are real and billed, so the pages mark them. */
    public function isProduction(): bool
    {
        return ApiEnvironment::Production === $this->record->environment;
    }

    public function firstWaybill(): ?string
    {
        return $this->record->waybills[0] ?? null;
    }

    /**
     * The tracking URL, only when it is an https link, so a stored value can never become a script link.
     */
    public function trackingUrl(): ?string
    {
        $url = $this->record->trackingUrl;

        return null !== $url && str_starts_with(strtolower($url), 'https://') ? $url : null;
    }

    /**
     * Host of the https tracking URL, lowercased, so the admin sees where the link leads before opening it (ADR-0013 F11).
     * Null when there is no valid https URL.
     */
    public function trackingHost(): ?string
    {
        $url = $this->trackingUrl();
        $host = null === $url ? null : parse_url($url, \PHP_URL_HOST);

        return is_string($host) && '' !== $host ? strtolower($host) : null;
    }

    /**
     * How the Sylius shipment's tracking number relates to this order's default waybill.
     *
     * Simulated wins over everything, then a missing waybill; an empty or whitespace-only Sylius value is
     * `empty`, the same number is `synced`, the waybill of another live order of the shipment is `other_order`
     * (ADR-0024 H10: Sylius keeps the oldest order's number), the waybill of a cancelled order of the shipment is `stale`
     * (ADR-0013 J1, J10: the plugin replaces it), anything else is `different`. The decision mirrors the writer
     * (ADR-0013 F3, F4, F7, J1) so the page and the write never disagree.
     *
     * @param string|null  $syliusTracking       `tracking` of the Sylius shipment as loaded; never logged or translated
     * @param list<string> $otherOrderWaybills   first waybills of the shipment's other live, non-simulated orders
     * @param list<string> $staleWaybills        waybills of the shipment's cancelled orders (StaleWaybills::among())
     *
     * @return self::TRACKING_*
     */
    public function trackingState(?string $syliusTracking, array $otherOrderWaybills = [], array $staleWaybills = []): string
    {
        if ($this->record->simulated) {
            return self::TRACKING_SIMULATED;
        }
        $waybill = $this->firstWaybill();
        if (null === $waybill || '' === trim($waybill)) {
            return self::TRACKING_NO_WAYBILL;
        }
        if (null === $syliusTracking || '' === trim($syliusTracking)) {
            return self::TRACKING_EMPTY;
        }

        if ($syliusTracking === $waybill) {
            return self::TRACKING_SYNCED;
        }

        if (\in_array($syliusTracking, $otherOrderWaybills, true)) {
            return self::TRACKING_OTHER_ORDER;
        }

        return \in_array($syliusTracking, $staleWaybills, true) ? self::TRACKING_STALE : self::TRACKING_DIFFERENT;
    }

    /**
     * Frozen request flattened for display; every part is optional because old snapshots may lack fields.
     *
     * @return array{
     *     recipient: array{person: string, company: string, postcode: string, city: string, pointId: ?string},
     *     parcels: list<array{lengthCm: ?int, widthCm: ?int, heightCm: ?int, weightGrams: ?int, amount: int}>,
     *     cod: ?array{amountMinor: int, currency: string, bankAccount: ?string},
     *     insuranceMinor: ?int,
     *     pickup: ?array{date: string, timeFrom: string, timeTo: string, noCourierOrder: bool},
     *     coverAddress: ?string,
     *     services: list<string>
     * }
     */
    public function request(): array
    {
        $snapshot = $this->record->requestSnapshot;
        $recipient = self::map($snapshot['recipient'] ?? null);
        $cod = self::map($snapshot['cash_on_delivery'] ?? null);
        $pickup = self::map($snapshot['pickup'] ?? null);
        $cover = self::map($snapshot['cover_address'] ?? null);
        $parcels = [];
        foreach (is_array($snapshot['parcels'] ?? null) ? $snapshot['parcels'] : [] as $parcel) {
            $parcel = self::map($parcel);
            $parcels[] = [
                'lengthCm' => self::int($parcel['length_cm'] ?? null),
                'widthCm' => self::int($parcel['width_cm'] ?? null),
                'heightCm' => self::int($parcel['height_cm'] ?? null),
                'weightGrams' => self::int($parcel['weight_grams'] ?? null),
                'amount' => self::int($parcel['amount'] ?? null) ?? 1,
            ];
        }
        $services = array_values(array_filter(
            is_array($snapshot['additional_services'] ?? null) ? $snapshot['additional_services'] : [],
            is_string(...),
        ));

        return [
            'recipient' => [
                'person' => self::string($recipient['person'] ?? null),
                'company' => self::string($recipient['company'] ?? null),
                'postcode' => self::string($recipient['postcode'] ?? null),
                'city' => self::string($recipient['city'] ?? null),
                'pointId' => is_string($recipient['point_id'] ?? null) && '' !== $recipient['point_id'] ? $recipient['point_id'] : null,
            ],
            'parcels' => $parcels,
            'cod' => [] === $cod ? null : [
                'amountMinor' => self::int($cod['amount_minor'] ?? null) ?? 0,
                'currency' => self::string($cod['currency'] ?? null),
                'bankAccount' => is_string($cod['bank_account'] ?? null) ? $cod['bank_account'] : null,
            ],
            'insuranceMinor' => self::int($snapshot['insurance_minor'] ?? null),
            'pickup' => [] === $pickup ? null : [
                'date' => self::string($pickup['date'] ?? null),
                'timeFrom' => self::string($pickup['time_from'] ?? null),
                'timeTo' => self::string($pickup['time_to'] ?? null),
                'noCourierOrder' => true === ($pickup['no_courier_order'] ?? null),
            ],
            'coverAddress' => [] === $cover ? null : self::string($cover['person'] ?? null),
            'services' => $services,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
