<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Class constraint of a COD payout bank account: the number must be present and a valid Polish NRB
 * or PL IBAN (WireFormat::polishBankAccount), the same rule the shipment draft applies, so what the
 * admin saves can never fail validation when a shipment is drafted.
 *
 * Attached through the "constraints" option of BankAccountType, not on the entity.
 *
 * @internal
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidBankAccount extends Constraint
{
    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return ValidBankAccountValidator::class;
    }
}
