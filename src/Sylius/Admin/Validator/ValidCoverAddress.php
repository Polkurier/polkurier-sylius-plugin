<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class constraint of a label address template (`cover_address`, P11a): it must pass the sender rules the
 * shipment request validation applies, with the limits of the `cover_address` block, so what the admin
 * saves can never fail validation when a draft uses it.
 *
 * Attached through the "constraints" option of CoverAddressType, not on the entity.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidCoverAddress extends Constraint
{
    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return ValidCoverAddressValidator::class;
    }
}
