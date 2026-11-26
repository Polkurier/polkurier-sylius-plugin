<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid\Filter;

use Sylius\Component\Grid\Data\DataSourceInterface;
use Sylius\Component\Grid\Filtering\FilterInterface;

/**
 * Sylius Grid filter type "polkurier_exact": matches one technical identifier exactly (ADR-0018, "Dostęp do danych").
 *
 * The stock "string" filter takes its comparison from the request (`criteria[name][type]=contains`), so a crafted URL
 * could turn an identifier lookup into a LIKE scan. This filter ignores any requested type and always compares with
 * equality on the configured field, which keeps the lookup on its index and makes the filter useless as a free-text
 * search. Used by the operation log grid (ShipmentAttemptGrid) for the correlation id and the order number; its form is
 * ExactValueFilterType, rendered with the Sylius admin string filter template (registered in
 * config/services/operation_log.php).
 *
 * @internal
 */
final class ExactValueFilter implements FilterInterface
{
    public const TYPE = 'polkurier_exact';

    /** Longer input cannot match any identifier the grids filter on; it is ignored instead of queried. */
    public const MAX_LENGTH = 64;

    /**
     * Restricts the data source to rows whose field equals the submitted value.
     *
     * @param mixed                $data    `['value' => string]` from the filter form or a bare string; empty input is ignored
     * @param array<string, mixed> $options `field`: the grid field path to compare (defaults to the filter name)
     */
    public function apply(DataSourceInterface $dataSource, string $name, $data, array $options): void
    {
        $value = \is_array($data) ? ($data['value'] ?? null) : $data;
        if (!\is_string($value)) {
            return;
        }

        $value = trim($value);
        if ('' === $value || mb_strlen($value) > self::MAX_LENGTH) {
            return;
        }

        $field = $options['field'] ?? $name;
        if (!\is_string($field)) {
            return;
        }

        $dataSource->restrict($dataSource->getExpressionBuilder()->equals($field, $value));
    }
}
