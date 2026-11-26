<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class constraint of a parcel template: its dimensions and weight must pass the same local rules
 * the shipment request validation applies to a parcel (ShipmentRequestValidator::validateParcel).
 *
 * Attached through the "constraints" option of ParcelTemplateType, not on the entity.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidParcelTemplate extends Constraint
{
    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return ValidParcelTemplateValidator::class;
    }
}
