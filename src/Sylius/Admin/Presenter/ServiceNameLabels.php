<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

/**
 * Labels of Polkurier services on one admin list: the service name from the API alone, with the code in parentheses
 * only when the same name stands for more than one code on that list (owner decision 2026-11-25, ADR-0008).
 *
 * Sylius admin presentation helper without dependencies, shared by the shipping method mapping form and grid, the
 * draft service select and the price comparison table, so the rule lives in one place. Built per rendered list from
 * (code, name) pairs. Names are compared trimmed, with collapsed whitespace and without case, so names that look the
 * same in HTML count as the same; a missing or blank name falls back to the code.
 *
 * @internal
 */
final class ServiceNameLabels
{
    /**
     * @param array<string, array<string, true>> $codesByName normalized name => set of codes using it
     */
    private function __construct(private readonly array $codesByName)
    {
    }

    /**
     * Collects the names of one list.
     *
     * @param iterable<array{0: string, 1: ?string}> $services pairs [code, name] of ONE list; a code may repeat
     *                                                         (e.g. two mappings of the same service)
     */
    public static function forList(iterable $services): self
    {
        $codesByName = [];
        foreach ($services as [$code, $name]) {
            $code = (string) $code;
            $codesByName[self::normalize(self::displayName($code, $name))][$code] = true;
        }

        return new self($codesByName);
    }

    /**
     * Name to show for a service: the trimmed API name, or the code when the name is missing or blank.
     *
     * @param string      $code service code
     * @param string|null $name service name from the API or the stored snapshot
     */
    public static function displayName(string $code, ?string $name): string
    {
        $name = trim((string) $name);

        return '' === $name ? $code : $name;
    }

    /**
     * Whether the code must be shown next to the name: another code of this list has the same name.
     * A pair that was not part of the list is never ambiguous.
     *
     * @param string      $code service code
     * @param string|null $name service name from the API or the stored snapshot
     */
    public function showsCode(string $code, ?string $name): bool
    {
        return \count($this->codesByName[self::normalize(self::displayName($code, $name))] ?? []) > 1;
    }

    /**
     * Label of a service on this list: "name", or "name (code)" when the name is shared with another code.
     *
     * @param string      $code service code
     * @param string|null $name service name from the API or the stored snapshot
     */
    public function label(string $code, ?string $name): string
    {
        $displayName = self::displayName($code, $name);

        return $this->showsCode($code, $name) ? sprintf('%s (%s)', $displayName, $code) : $displayName;
    }

    private static function normalize(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', $name));
    }
}
