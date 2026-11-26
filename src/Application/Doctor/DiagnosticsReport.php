<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Result of one RunDiagnostics run, in the order the checks ran.
 *
 * Read model for the command (exit code, table) and for the dashboard card of the same checks.
 *
 * @internal
 */
final readonly class DiagnosticsReport
{
    /**
     * @param list<CheckResult> $results
     */
    public function __construct(public array $results)
    {
    }

    /** True when at least one check ended with an error; the command then exits with 1. */
    public function hasErrors(): bool
    {
        return $this->count(CheckStatus::Error) > 0;
    }

    /** The most severe status of the report; ok for an empty one. */
    public function worst(): CheckStatus
    {
        $worst = CheckStatus::Ok;
        foreach ($this->results as $result) {
            if ($result->status->severity() > $worst->severity()) {
                $worst = $result->status;
            }
        }

        return $worst;
    }

    /** Number of results with the given status. */
    public function count(CheckStatus $status): int
    {
        return \count(array_filter($this->results, static fn (CheckResult $result): bool => $result->status === $status));
    }
}
