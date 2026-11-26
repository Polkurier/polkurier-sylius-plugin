<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Use case behind `polkurier:diagnose` and the dashboard card: runs every registered check and collects the results.
 *
 * Offline by construction: the checks read configuration, stored settings and local state only. A check that throws
 * does not abort the run; it becomes one error result carrying the exception class (never its message, which could hold
 * input), so one broken check cannot hide the others.
 *
 * @internal
 */
final class RunDiagnostics
{
    /**
     * @param iterable<string, DiagnosticCheck> $checks keyed by a stable check name, in the order they are shown
     */
    public function __construct(private readonly iterable $checks)
    {
    }

    /**
     * @param bool $requireSharedStores multi-server mode: local lock/cache stores are errors, unknown ones warnings
     */
    public function __invoke(bool $requireSharedStores = false): DiagnosticsReport
    {
        $results = [];
        foreach ($this->checks as $name => $check) {
            try {
                array_push($results, ...$check->run($requireSharedStores));
            } catch (\Throwable $exception) {
                $results[] = new CheckResult(
                    (string) $name,
                    CheckStatus::Error,
                    sprintf('The check failed unexpectedly (%s); see the application log.', get_debug_type($exception)),
                );
            }
        }

        return new DiagnosticsReport($results);
    }
}
