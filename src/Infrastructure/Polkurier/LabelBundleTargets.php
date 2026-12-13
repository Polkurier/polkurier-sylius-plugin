<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier;

use Polkurier\SyliusPlugin\Application\Port\LabelBundleProvider;
use Polkurier\SyliusPlugin\Application\Port\Query\LabelTarget;

/**
 * Input check shared by the LabelBundleProvider adapters (ADR-0028 K14): both transports refuse the same lists, before
 * anything is "sent".
 *
 * Infrastructure helper used by SdkLabelProvider and MockLabelProvider only.
 *
 * @internal
 */
final class LabelBundleTargets
{
    private function __construct()
    {
    }

    /**
     * The order numbers of a combined label request, in the given order.
     *
     * @param array<mixed> $targets the list handed to LabelBundleProvider::fetchMany()
     *
     * @return non-empty-list<string> the order numbers
     *
     * @throws \InvalidArgumentException when the list is empty, longer than LabelBundleProvider::MAX_TARGETS, holds
     *                                   something else than a LabelTarget or names a number twice
     */
    public static function orderNumbers(array $targets): array
    {
        if ([] === $targets || \count($targets) > LabelBundleProvider::MAX_TARGETS) {
            throw new \InvalidArgumentException(\sprintf('A combined label needs 1 to %d order numbers.', LabelBundleProvider::MAX_TARGETS));
        }

        $numbers = [];
        foreach ($targets as $target) {
            if (!$target instanceof LabelTarget) {
                throw new \InvalidArgumentException('A combined label takes LabelTarget items only.');
            }
            if (isset($numbers[$target->orderNumber])) {
                throw new \InvalidArgumentException('A combined label names every order number once.');
            }
            $numbers[$target->orderNumber] = true;
        }

        return array_map(strval(...), array_keys($numbers));
    }
}
