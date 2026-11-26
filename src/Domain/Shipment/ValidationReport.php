<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Result of ShipmentRequestValidator: every problem found, in field order.
 *
 * A request may be sent only when the report has no errors; warnings are shown to the admin but
 * do not block. Contains only paths and codes, so it is safe to log and to render.
 *
 * @internal
 */
final class ValidationReport
{
    /**
     * @param list<Problem> $problems
     */
    public function __construct(private readonly array $problems = [])
    {
    }

    /**
     * @return list<Problem>
     */
    public function getProblems(): array
    {
        return $this->problems;
    }

    /**
     * @return list<Problem>
     */
    public function getErrors(): array
    {
        return array_values(array_filter($this->problems, static fn (Problem $problem): bool => $problem->isError()));
    }

    /**
     * @return list<Problem>
     */
    public function getWarnings(): array
    {
        return array_values(array_filter($this->problems, static fn (Problem $problem): bool => !$problem->isError()));
    }

    /** Whether the request may be sent: no problem of error severity. */
    public function isSendable(): bool
    {
        return [] === $this->getErrors();
    }

    /**
     * Problems reported for one field path.
     *
     * @return list<Problem>
     */
    public function forPath(string $path): array
    {
        return array_values(array_filter($this->problems, static fn (Problem $problem): bool => $path === $problem->path));
    }
}
