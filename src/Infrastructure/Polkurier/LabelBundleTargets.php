<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier;

use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;

/**
 * Input check shared by the LabelBundleProvider and ProtocolBundleProvider adapters (ADR-0028 K14, ADR-0033 P13): both
 * transports refuse the same lists, before anything is "sent".
 *
 * Infrastructure helper used by the SDK and mock label and protocol providers only.
 *
 * @internal
 */
final class LabelBundleTargets
{
    private function __construct()
    {
    }

    /**
     * The order numbers of a combined document request, in the given order.
     *
     * @param array<mixed> $targets  the list handed to LabelBundleProvider::fetchMany() or ProtocolBundleProvider::fetchMany()
     * @param string       $document what is requested, for the exception message ("combined label", "combined protocol")
     * @param int          $max      the port's MAX_TARGETS
     *
     * @return non-empty-list<string> the order numbers
     *
     * @throws \InvalidArgumentException when the list is empty, longer than $max, holds
     *                                   something else than a LabelTarget or names a number twice
     */
    public static function orderNumbers(array $targets, string $document = 'combined label', int $max = LabelBundleProvider::MAX_TARGETS): array
    {
        if ([] === $targets || \count($targets) > $max) {
            throw new \InvalidArgumentException(\sprintf('A %s needs 1 to %d order numbers.', $document, $max));
        }

        $numbers = [];
        foreach ($targets as $target) {
            if (!$target instanceof LabelTarget) {
                throw new \InvalidArgumentException(\sprintf('A %s takes LabelTarget items only.', $document));
            }
            if (isset($numbers[$target->orderNumber])) {
                throw new \InvalidArgumentException(\sprintf('A %s names every order number once.', $document));
            }
            $numbers[$target->orderNumber] = true;
        }

        return array_map(strval(...), array_keys($numbers));
    }
}
