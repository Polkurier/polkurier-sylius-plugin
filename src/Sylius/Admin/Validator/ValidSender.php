<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class constraint of a sender address: it must pass the same local rules the shipment request
 * validation applies to the sender (ShipmentRequestValidator::validateSender), so what the admin
 * saves can never fail validation when a shipment is drafted.
 *
 * Attached through the "constraints" option of SenderType, not on the entity.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidSender extends Constraint
{
    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return ValidSenderValidator::class;
    }
}
