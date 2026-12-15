<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Bulk;

use Polkurier\SyliusPlugin\Application\Bulk\BulkCreateReport;
use Polkurier\SyliusPlugin\Application\Bulk\BulkRowOutcome;
use Polkurier\SyliusPlugin\Application\Bulk\BulkStop;
use Polkurier\SyliusPlugin\Application\Submission\CreateOrderHint;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Keeps the results of the admin's recent bulk runs in the session, so the bulk page can show them after the
 * post/redirect/get of the create POST (ADR-0028 K12).
 *
 * Sylius admin adapter used by BulkCreateShipmentsAction (write) and BulkShipmentsPageAction (read). Each run is stored
 * under a random token that goes into the redirect URL (`run=`); only ids and codes are stored (BulkRunResultRow),
 * never names, addresses, the request or API texts. Only the last few runs are kept, so the session stays small; a
 * token of another session or an expired one simply shows no results.
 *
 * Each run also keeps the time it was stored (`at`, Unix seconds). When a proxy times out the admin loses the redirect
 * while the run still finishes and is remembered; latestFor() lets the bulk page offer the newest recent run that
 * covered any of the shipments on the page, without the token (session only, nothing is written to the database).
 *
 * @internal
 */
final class BulkResultsMemory
{
    public const SESSION_KEY = 'polkurier_bulk_runs';

    /** Runs kept per session; older ones are dropped. */
    public const KEEP = 5;

    /** How long after it was stored a run is still offered by latestFor(), in seconds. */
    public const RECENT_SECONDS = 900;

    private const TOKEN_PATTERN = '/^[0-9a-f]{32}\z/';

    private const CODE_PATTERN = '/^[A-Za-z0-9_.-]{1,64}\z/';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Stores a run and returns its token.
     *
     * @param BulkCreateReport                   $report       the run
     * @param array<int, string>                 $orderNumbers Sylius order number per shipment id
     * @param list<BulkRunResultRow>             $refused      ticked rows refused before the run (not selectable); listed first
     *
     * @return string the run token for the result URL
     */
    public function remember(BulkCreateReport $report, array $orderNumbers, array $refused = []): string
    {
        $rows = array_map(self::rowToArray(...), $refused);
        foreach ($report->rows as $row) {
            $create = $row->report;
            $rows[] = self::rowToArray(new BulkRunResultRow(
                $row->shipmentId,
                $orderNumbers[$row->shipmentId] ?? '',
                $row->outcome->value,
                $create?->refusal?->value,
                $create?->outcome->value,
                $create?->failure?->category->value,
                self::code($create?->failure?->apiErrorCode),
                $create?->correlationId,
                $create?->simulated ?? false,
                $create?->unsaved ?? false,
                $create?->failure?->refusalReason?->value,
                CreateOrderHint::ofFailure($create?->failure)?->value,
            ));
        }

        $token = bin2hex(random_bytes(16));
        $session = $this->requestStack->getSession();
        $runs = $session->get(self::SESSION_KEY, []);
        $runs = \is_array($runs) ? $runs : [];
        $runs[$token] = ['correlation' => $report->correlationId, 'stop' => $report->stop?->value, 'at' => $this->clock->now()->getTimestamp(), 'rows' => $rows];
        $session->set(self::SESSION_KEY, \array_slice($runs, -self::KEEP, null, true));

        return $token;
    }

    /**
     * The run stored under the token in the current session, or null.
     *
     * @param string $token the `run` query value; anything malformed gives null
     */
    public function recall(string $token): ?BulkRunResult
    {
        if (1 !== preg_match(self::TOKEN_PATTERN, $token)) {
            return null;
        }
        $runs = $this->requestStack->getSession()->get(self::SESSION_KEY, []);
        $run = \is_array($runs) ? ($runs[$token] ?? null) : null;
        if (!\is_array($run) || !\is_string($run['correlation'] ?? null) || !\is_array($run['rows'] ?? null)) {
            return null;
        }

        $rows = [];
        foreach ($run['rows'] as $row) {
            if (\is_array($row) && \is_int($row['shipment'] ?? null) && null !== BulkRowOutcome::tryFrom((string) ($row['outcome'] ?? ''))) {
                $rows[] = new BulkRunResultRow(
                    $row['shipment'],
                    \is_string($row['order'] ?? null) ? $row['order'] : '',
                    (string) $row['outcome'],
                    self::code($row['refusal'] ?? null),
                    self::code($row['create'] ?? null),
                    self::code($row['category'] ?? null),
                    self::code($row['api_code'] ?? null),
                    self::code($row['correlation'] ?? null),
                    true === ($row['simulated'] ?? false),
                    true === ($row['unsaved'] ?? false),
                    self::code($row['reason'] ?? null),
                    self::code($row['hint'] ?? null),
                );
            }
        }
        $stop = BulkStop::tryFrom((string) ($run['stop'] ?? ''));

        return new BulkRunResult($run['correlation'], $stop?->value, $rows);
    }

    /**
     * Token of the newest run stored within the last RECENT_SECONDS that covered any of the given shipments, or null.
     *
     * Lets the bulk page point the admin back to a run whose redirect was lost (proxy timeout while the run went on).
     * A run "covers" a shipment when one of its result rows names it, whatever the outcome (created, skipped, refused or
     * not started): the result panel of that run says what happened to it. Entries without a valid token, time or rows
     * (older plugin versions, tampering) and entries dated in the future are ignored.
     *
     * @param list<int>          $shipmentIds Sylius shipment ids of the current selection
     * @param \DateTimeImmutable $now         current time (the caller's clock)
     *
     * @return string|null the run token for the `run` query parameter
     */
    public function latestFor(array $shipmentIds, \DateTimeImmutable $now): ?string
    {
        if ([] === $shipmentIds) {
            return null;
        }
        $runs = $this->requestStack->getSession()->get(self::SESSION_KEY, []);
        if (!\is_array($runs)) {
            return null;
        }

        $wanted = array_flip($shipmentIds);
        $nowSeconds = $now->getTimestamp();
        $latest = null;
        $latestAt = null;
        foreach ($runs as $token => $run) {
            if (!\is_string($token) || 1 !== preg_match(self::TOKEN_PATTERN, $token) || !\is_array($run) ||
                !\is_int($run['at'] ?? null) || !\is_array($run['rows'] ?? null)) {
                continue;
            }
            $age = $nowSeconds - $run['at'];
            if ($age < 0 || $age > self::RECENT_SECONDS || (null !== $latestAt && $run['at'] < $latestAt)) {
                continue;
            }
            foreach ($run['rows'] as $row) {
                if (\is_array($row) && \is_int($row['shipment'] ?? null) && isset($wanted[$row['shipment']])) {
                    $latest = $token;
                    $latestAt = $run['at'];

                    break;
                }
            }
        }

        return $latest;
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    private static function rowToArray(BulkRunResultRow $row): array
    {
        return [
            'shipment' => $row->shipmentId,
            'order' => $row->orderNumber,
            'outcome' => $row->outcome,
            'refusal' => $row->refusal,
            'create' => $row->createOutcome,
            'category' => $row->category,
            'api_code' => $row->apiCode,
            'correlation' => $row->correlationId,
            'simulated' => $row->simulated,
            'unsaved' => $row->unsaved,
            'reason' => $row->reason,
            'hint' => $row->hint,
        ];
    }

    /** A code-shaped value or null: guards the session against anything that is not a short identifier. */
    private static function code(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match(self::CODE_PATTERN, $value) ? $value : null;
    }
}
