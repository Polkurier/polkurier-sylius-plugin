<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Polkurier\SyliusPlugin\Domain\Shipment\WireFormat;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\BankAccountInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Checks the number of a BankAccount against the domain rule and reports a violation on the
 * "number" field.
 *
 * The messages carry no value: a bank account number is sensitive (ADR-0011 D7) and must not be
 * echoed back in error output.
 *
 * @internal
 */
final class ValidBankAccountValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidBankAccount) {
            throw new UnexpectedTypeException($constraint, ValidBankAccount::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof BankAccountInterface) {
            throw new UnexpectedValueException($value, BankAccountInterface::class);
        }

        $number = $value->getNumber();
        $message = match (true) {
            null === $number || '' === trim($number) => 'polkurier_sylius.bank_account.number_required',
            null === WireFormat::polishBankAccount($number) => 'polkurier_sylius.bank_account.number_invalid',
            default => null,
        };
        if (null !== $message) {
            $this->context->buildViolation($message)->atPath('number')->addViolation();
        }
    }
}
