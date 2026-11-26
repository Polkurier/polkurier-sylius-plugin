<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * What StoreClassifier found out about one store: its kind and the adapter classes behind any decorators.
 *
 * @internal
 */
final readonly class StoreClassification
{
    /**
     * @param list<string> $adapters short class names of the innermost adapters, e.g. ["FlockStore"]; never empty
     */
    public function __construct(public StoreKind $kind, public array $adapters)
    {
    }

    /** "FlockStore" or "ArrayAdapter, RedisAdapter" for a chain. */
    public function describe(): string
    {
        return implode(', ', $this->adapters);
    }
}
