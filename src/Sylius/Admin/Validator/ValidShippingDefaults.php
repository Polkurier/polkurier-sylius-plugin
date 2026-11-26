<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class constraint of the channel shipping defaults: the description template must satisfy the domain
 * rule (DescriptionTemplate::violation, the same one the shipment draft relies on) and a fixed
 * insurance mode needs a positive amount within a sane upper bound.
 *
 * Attached through the "constraints" option of ShippingDefaultsType, not on the entity. A non-fixed
 * mode never reaches this check with a stale amount: the form clears it before validation.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidShippingDefaults extends Constraint
{
    /** Upper bound of a fixed declared value in grosze (1 000 000 PLN); a typo guard, not an API limit. */
    public const MAX_INSURANCE_MINOR = 100_000_000;

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return ValidShippingDefaultsValidator::class;
    }
}
