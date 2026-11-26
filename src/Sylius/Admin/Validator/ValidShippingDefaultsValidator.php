<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;
use Polkurier\SyliusPlugin\Domain\Shipment\DescriptionTemplate;
use Polkurier\SyliusPlugin\Domain\Shipment\InsuranceDefaultMode;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelShippingDefaultsInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Validates the description template and the fixed insurance amount of a channel's shipping defaults
 * and reports each violation on its own form field: "descriptionTemplate", and "insuranceAmountMinor", the
 * property behind the "insuranceAmount" field (the form maps violations by property path).
 *
 * The amount is checked only in the fixed mode; in the other modes it is irrelevant (the form drops it).
 * The default services (P13 S2) must be known codes that a channel may enable by default, reported on "defaultServices";
 * the form's choice already refuses others, this keeps the rule when the entity is filled another way.
 *
 * @internal
 */
final class ValidShippingDefaultsValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidShippingDefaults) {
            throw new UnexpectedTypeException($constraint, ValidShippingDefaults::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof ChannelShippingDefaultsInterface) {
            throw new UnexpectedValueException($value, ChannelShippingDefaultsInterface::class);
        }

        $message = match (DescriptionTemplate::violation($value->getDescriptionTemplate() ?? '')) {
            DescriptionTemplate::VIOLATION_BLANK => 'polkurier_sylius.shipping_defaults.description_blank',
            DescriptionTemplate::VIOLATION_NON_ASCII => 'polkurier_sylius.shipping_defaults.description_non_ascii',
            DescriptionTemplate::VIOLATION_TOO_LONG => 'polkurier_sylius.shipping_defaults.description_too_long',
            default => null,
        };
        if (null !== $message) {
            $this->context->buildViolation($message)->atPath('descriptionTemplate')->addViolation();
        }

        foreach ($value->getDefaultServices() as $code) {
            if (!(AdditionalService::tryFrom($code)?->isChannelDefaultCandidate() ?? false)) {
                $this->context->buildViolation('polkurier_sylius.shipping_defaults.default_services_invalid')->atPath('defaultServices')->addViolation();

                break;
            }
        }

        if (InsuranceDefaultMode::Fixed !== $value->getInsuranceMode()) {
            return;
        }
        $amount = $value->getInsuranceAmountMinor();
        $message = match (true) {
            null === $amount || $amount <= 0 => 'polkurier_sylius.shipping_defaults.insurance_amount_required',
            $amount > ValidShippingDefaults::MAX_INSURANCE_MINOR => 'polkurier_sylius.shipping_defaults.insurance_amount_too_high',
            default => null,
        };
        if (null !== $message) {
            $this->context->buildViolation($message)->atPath('insuranceAmountMinor')->addViolation();
        }
    }
}
