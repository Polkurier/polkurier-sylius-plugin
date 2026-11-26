<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor;

/**
 * Classifies a Symfony lock store, lock factory or cache pool as local, shared or unknown (ADR-0018 D7).
 *
 * Judged by adapter class only, so the plugin needs no connection to the backend. Decorators (traceable, tag-aware,
 * proxy and chain adapters, combined stores, the lock factory) are unwrapped by reading their private fields; when a
 * field cannot be read the result is "unknown". Several inner adapters count as the worst of them (local, then
 * unknown, then shared), because one server-local layer is enough to make the state diverge between servers. Known
 * limitation: a PDO or DBAL store pointing at a per-server SQLite file is still reported as shared.
 * Used by StoreCheck; has no dependencies.
 *
 * @internal
 */
final class StoreClassifier
{
    /** Stores and pools whose state lives on one server (disk, shared memory, process memory). */
    private const LOCAL = [
        'Symfony\Component\Lock\Store\FlockStore',
        'Symfony\Component\Lock\Store\SemaphoreStore',
        'Symfony\Component\Lock\Store\InMemoryStore',
        'Symfony\Component\Lock\Store\NullStore',
        'Symfony\Component\Cache\Adapter\FilesystemAdapter',
        'Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter',
        'Symfony\Component\Cache\Adapter\PhpFilesAdapter',
        'Symfony\Component\Cache\Adapter\PhpArrayAdapter',
        'Symfony\Component\Cache\Adapter\ArrayAdapter',
        'Symfony\Component\Cache\Adapter\ApcuAdapter',
        'Symfony\Component\Cache\Adapter\NullAdapter',
    ];

    /** Stores and pools backed by a network service every server reaches. */
    private const SHARED = [
        'Symfony\Component\Lock\Store\RedisStore',
        'Symfony\Component\Lock\Store\MemcachedStore',
        'Symfony\Component\Lock\Store\PdoStore',
        'Symfony\Component\Lock\Store\DoctrineDbalStore',
        'Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore',
        'Symfony\Component\Lock\Store\PostgreSqlStore',
        'Symfony\Component\Lock\Store\MongoDbStore',
        'Symfony\Component\Lock\Store\ZookeeperStore',
        'Symfony\Component\Cache\Adapter\RedisAdapter',
        'Symfony\Component\Cache\Adapter\RedisTagAwareAdapter',
        'Symfony\Component\Cache\Adapter\MemcachedAdapter',
        'Symfony\Component\Cache\Adapter\PdoAdapter',
        'Symfony\Component\Cache\Adapter\DoctrineDbalAdapter',
    ];

    /** Wrapper class => private fields holding the wrapped store(s); a field holds one object or a list of them. */
    private const DECORATORS = [
        'Symfony\Component\Lock\LockFactory' => ['store'],
        'Symfony\Component\Lock\Store\CombinedStore' => ['stores'],
        'Symfony\Component\Cache\Adapter\TraceableAdapter' => ['pool'],
        'Symfony\Component\Cache\Adapter\TagAwareAdapter' => ['pool', 'tags'],
        'Symfony\Component\Cache\Adapter\ProxyAdapter' => ['pool'],
        'Symfony\Component\Cache\Adapter\ChainAdapter' => ['adapters'],
    ];

    /**
     * @param object $store a LockFactory, a lock store or a PSR-6 cache pool
     *
     * @return StoreClassification the kind and the adapters it was judged by
     */
    public function classify(object $store): StoreClassification
    {
        $leaves = [];
        $this->collect($store, $leaves, 0);

        $worst = StoreKind::Shared;
        $names = [];
        foreach ($leaves as [$kind, $name]) {
            $names[$name] = $name;
            if (self::rank($kind) > self::rank($worst)) {
                $worst = $kind;
            }
        }

        return new StoreClassification([] === $leaves ? StoreKind::Unknown : $worst, [] === $leaves ? [$this->shortName($store)] : array_values($names));
    }

    /**
     * @param list<array{StoreKind, string}> $leaves
     */
    private function collect(object $store, array &$leaves, int $depth): void
    {
        foreach (self::DECORATORS as $decorator => $fields) {
            if (!$store instanceof $decorator) {
                continue;
            }
            $inner = [];
            foreach ($fields as $field) {
                $value = $this->read($store, $field);
                foreach (\is_array($value) ? $value : [$value] as $item) {
                    if (\is_object($item) && !\in_array($item, $inner, true)) {
                        $inner[] = $item;
                    }
                }
            }
            if ([] === $inner || $depth > 8) {
                $leaves[] = [StoreKind::Unknown, $this->shortName($store)];

                return;
            }
            foreach ($inner as $item) {
                $this->collect($item, $leaves, $depth + 1);
            }

            return;
        }

        $leaves[] = [$this->kindOf($store), $this->shortName($store)];
    }

    private function kindOf(object $store): StoreKind
    {
        foreach (self::LOCAL as $class) {
            if ($store instanceof $class) {
                return StoreKind::Local;
            }
        }
        foreach (self::SHARED as $class) {
            if ($store instanceof $class) {
                return StoreKind::Shared;
            }
        }

        return StoreKind::Unknown;
    }

    /** Reads a private or protected field declared anywhere in the class chain; null when there is none. */
    private function read(object $object, string $field): mixed
    {
        for ($class = new \ReflectionClass($object); false !== $class; $class = $class->getParentClass()) {
            if ($class->hasProperty($field) && $class->getProperty($field)->getDeclaringClass()->getName() === $class->getName()) {
                $property = $class->getProperty($field);

                return $property->isInitialized($object) ? $property->getValue($object) : null;
            }
        }

        return null;
    }

    private function shortName(object $object): string
    {
        $name = $object::class;
        if (str_contains($name, '@anonymous')) {
            return 'anonymous class';
        }
        $position = strrpos($name, '\\');

        return false === $position ? $name : substr($name, $position + 1);
    }

    private static function rank(StoreKind $kind): int
    {
        return match ($kind) {
            StoreKind::Shared => 0,
            StoreKind::Unknown => 1,
            StoreKind::Local => 2,
        };
    }
}
