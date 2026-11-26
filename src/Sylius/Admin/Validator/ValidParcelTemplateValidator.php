<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ParcelTemplateInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Runs the domain parcel rules on a ParcelTemplate and reports each error on the property behind
 * the form field (the weight form field is the weightGrams property).
 *
 * @internal
 */
final class ValidParcelTemplateValidator extends ConstraintValidator
{
    /** Domain problem path to the property (form field) it is reported on. */
    private const PROPERTIES = [
        'packs[0].length' => 'lengthCm',
        'packs[0].width' => 'widthCm',
        'packs[0].height' => 'heightCm',
        'packs[0].weight' => 'weightGrams',
    ];

    public function __construct(
        private readonly ShipmentRequestValidator $shipmentRequestValidator = new ShipmentRequestValidator(),
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidParcelTemplate) {
            throw new UnexpectedTypeException($constraint, ValidParcelTemplate::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof ParcelTemplateInterface) {
            throw new UnexpectedValueException($value, ParcelTemplateInterface::class);
        }

        foreach ($this->shipmentRequestValidator->validateParcel($value->toParcel())->getErrors() as $problem) {
            $builder = $this->context->buildViolation(match ($problem->code) {
                Problem::NOT_POSITIVE, Problem::OUT_OF_RANGE => 'polkurier_sylius.shipment_problem.' . $problem->code,
                default => 'polkurier_sylius.shipment_problem.invalid',
            });
            if (isset(self::PROPERTIES[$problem->path])) {
                $builder->atPath(self::PROPERTIES[$problem->path]);
            }
            $builder->addViolation();
        }
    }
}
