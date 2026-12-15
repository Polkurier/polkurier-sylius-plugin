<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;

/**
 * Reports how long one bulk "send selected" request can take and warns when PHP itself would cut it short
 * (audit ARCH-17 / API-12).
 *
 * A bulk run creates orders one after another inside a single web request: it starts no new order after
 * `bulk.time_budget`, but the order in flight still finishes, and every guarded API call can wait for the API host
 * lock twice (before and after the call). The worst request time is therefore
 * W = time_budget + 2 x (timeouts.total + 2 x guard wait). The message always states W and reminds that the reverse
 * proxy timeout and PHP-FPM `request_terminate_timeout` must be higher: PHP cannot read either of them, so the check
 * never claims they are fine.
 *
 * What PHP can see is its own `max_execution_time`. The check warns only when it runs under a web SAPI (not cli or
 * phpdbg, where the limit does not apply to the admin request), the limit is set (> 0), lower than W and cannot be
 * raised because `set_time_limit` is unavailable or disabled (ExecutionTimeLimit raises it otherwise). Part of the
 * doctor (`polkurier:diagnose` and the "Configuration check" card of the integration health page, which runs it
 * in the web SAPI).
 *
 * @internal
 */
final class BulkRequestTimeCheck implements DiagnosticCheck
{
    public const ID = 'bulk.request_time';

    /** SAPIs whose own limits say nothing about the admin web request. */
    private const CLI_SAPIS = ['cli', 'phpdbg'];

    /**
     * @param int                                                                         $timeBudgetSeconds   `polkurier_sylius.bulk.time_budget`
     * @param float                                                                       $totalTimeoutSeconds `polkurier_sylius.timeouts.total`: longest single API call
     * @param float                                                                       $guardWaitSeconds    longest wait for the API host lock, once per lock taken (CacheApiHostGuard::MAX_LOCK_WAIT_SECONDS)
     * @param \Closure(): array{sapi: string, max_execution_time: int, can_raise: bool}|null $runtime             reader of the PHP runtime limits; null reads the current process (tests inject one)
     */
    public function __construct(
        private readonly int $timeBudgetSeconds,
        private readonly float $totalTimeoutSeconds,
        private readonly float $guardWaitSeconds,
        private readonly ?\Closure $runtime = null,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $worst = $this->worstRequestSeconds();
        $runtime = null === $this->runtime ? self::currentRuntime() : ($this->runtime)();
        $limits = sprintf(
            'A bulk run can take up to %d s (bulk.time_budget %d s + 2 x (timeouts.total %s s + 2 x %s s host lock wait)). The reverse proxy timeout and PHP-FPM request_terminate_timeout must be higher; PHP cannot see them, so check them on the server.',
            $worst,
            $this->timeBudgetSeconds,
            self::seconds($this->totalTimeoutSeconds),
            self::seconds($this->guardWaitSeconds),
        );

        $limit = $runtime['max_execution_time'];
        if (!\in_array($runtime['sapi'], self::CLI_SAPIS, true) && $limit > 0 && $limit < $worst && !$runtime['can_raise']) {
            return [new CheckResult(self::ID, CheckStatus::Warning, sprintf(
                'max_execution_time is %d s and set_time_limit is unavailable, so PHP stops a bulk run before it can finish. Raise max_execution_time to at least %d s or lower bulk.time_budget. %s',
                $limit,
                $worst,
                $limits,
            ))];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, $limits)];
    }

    /** W rounded up to whole seconds: the budget, then the order in flight with both host lock waits, twice. */
    private function worstRequestSeconds(): int
    {
        return (int) ceil($this->timeBudgetSeconds + 2 * ($this->totalTimeoutSeconds + 2 * $this->guardWaitSeconds));
    }

    /**
     * Limits of the current process. `set_time_limit` counts as available only when it exists and is not listed in
     * `disable_functions` (PHP 8 already removes disabled functions, the list check covers unusual builds).
     *
     * @return array{sapi: string, max_execution_time: int, can_raise: bool}
     */
    private static function currentRuntime(): array
    {
        $disabled = array_map(trim(...), explode(',', (string) \ini_get('disable_functions')));

        return [
            'sapi' => \PHP_SAPI,
            'max_execution_time' => (int) \ini_get('max_execution_time'),
            'can_raise' => \function_exists('set_time_limit') && !\in_array('set_time_limit', $disabled, true),
        ];
    }

    /** A seconds value without a needless fraction: 55.0 as "55", 2.5 as "2.5". */
    private static function seconds(float $value): string
    {
        return rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');
    }
}
