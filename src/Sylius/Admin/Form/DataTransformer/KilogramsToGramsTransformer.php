<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Form\DataTransformer;

use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * Model transformer that lets the admin type a parcel weight in kilograms while the entity keeps
 * whole grams (the unit the domain and the API mapping work in).
 *
 * Used by ParcelTemplateType on the "weight" field, between the model (int grams) and the
 * NumberType (float kilograms). Fractions of a gram are rounded half up.
 *
 * @implements DataTransformerInterface<int, float|null>
 *
 * @internal
 */
final class KilogramsToGramsTransformer implements DataTransformerInterface
{
    /** Guards the float to int cast; far above any weight the form constraints accept. */
    private const MAX_GRAMS = 1_000_000_000_000;

    /**
     * @param mixed $value grams or null
     *
     * @return float|null kilograms, null for null
     *
     * @throws TransformationFailedException when the value is not an integer number of grams
     */
    public function transform(mixed $value): ?float
    {
        if (null === $value) {
            return null;
        }
        if (!\is_int($value)) {
            throw new TransformationFailedException('Expected an integer number of grams.');
        }

        return $value / 1000;
    }

    /**
     * @param mixed $value kilograms as the number field submits them (float, numeric string, null or empty string)
     *
     * @return int|null whole grams, null for an empty value
     *
     * @throws TransformationFailedException when the value is not a finite, non-negative number
     */
    public function reverseTransform(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_int($value) && !\is_float($value) && !(\is_string($value) && is_numeric($value))) {
            throw new TransformationFailedException('Expected a number of kilograms.');
        }

        $kilograms = (float) $value;
        if (!is_finite($kilograms) || $kilograms < 0) {
            throw new TransformationFailedException('Expected a non-negative number of kilograms.');
        }

        // The inner round removes binary float noise (1.0005 * 1000 = 1000.4999...) before half up.
        $grams = round(round($kilograms * 1000, 6), 0, \PHP_ROUND_HALF_UP);
        if ($grams > self::MAX_GRAMS) {
            throw new TransformationFailedException('The weight is out of range.');
        }

        return (int) $grams;
    }
}
