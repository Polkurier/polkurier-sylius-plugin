<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Polkurier\SyliusPlugin\Domain\Carrier\PointServiceRegistry;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\SenderInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Runs the domain sender rules on a Sender and reports each error on the form field it concerns.
 *
 * Besides the domain rules it checks the drop-off point as a pair: a point id needs a provider, a
 * provider needs a point id, and the provider must be one of PointServiceRegistry::SENDER_SERVICES.
 * Violations use the entity property paths (`pointProvider`, `pointId`).
 *
 * Domain problems carry only a path and a code, never the value, so the violations contain no
 * personal data. Warnings are advisory in the domain and are not shown here.
 *
 * @internal
 */
final class ValidSenderValidator extends ConstraintValidator
{
    /** Domain problem path to the property (form field) it is reported on. */
    private const PROPERTIES = [
        'sender.person' => 'person',
        'sender.company' => 'company',
        'sender.street' => 'street',
        'sender.housenumber' => 'houseNumber',
        'sender.flatnumber' => 'flatNumber',
        'sender.country' => 'countryCode',
        'sender.postcode' => 'postcode',
        'sender.city' => 'city',
        'sender.email' => 'email',
        'sender.phone' => 'phone',
        'sender.point_id' => 'pointId',
    ];

    public function __construct(
        private readonly ShipmentRequestValidator $shipmentRequestValidator = new ShipmentRequestValidator(),
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidSender) {
            throw new UnexpectedTypeException($constraint, ValidSender::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof SenderInterface) {
            throw new UnexpectedValueException($value, SenderInterface::class);
        }

        foreach ($this->shipmentRequestValidator->validateSender($value->toParty())->getErrors() as $problem) {
            $builder = $this->context->buildViolation(self::messageFor($problem));
            if (isset(self::PROPERTIES[$problem->path])) {
                $builder->atPath(self::PROPERTIES[$problem->path]);
            }
            $builder->addViolation();
        }

        $this->validatePoint($value);
    }

    private function validatePoint(SenderInterface $sender): void
    {
        $provider = $sender->getPointProvider();
        $hasPoint = null !== $sender->getPointId();

        if (null !== $provider && !\in_array($provider, self::providers(), true)) {
            $this->context->buildViolation('polkurier_sylius.sender.point_provider_invalid')->atPath('pointProvider')->addViolation();
        } elseif ($hasPoint && null === $provider) {
            $this->context->buildViolation('polkurier_sylius.sender.point_provider_required')->atPath('pointProvider')->addViolation();
        }
        if (null !== $provider && !$hasPoint) {
            $this->context->buildViolation('polkurier_sylius.sender.point_id_required')->atPath('pointId')->addViolation();
        }
    }

    /** @return list<string> */
    private static function providers(): array
    {
        return array_values(array_unique(PointServiceRegistry::SENDER_SERVICES));
    }

    private static function messageFor(Problem $problem): string
    {
        if ('sender.postcode' === $problem->path && Problem::INVALID_FORMAT === $problem->code) {
            return 'polkurier_sylius.shipment_problem.postcode_invalid_format';
        }

        return match ($problem->code) {
            Problem::REQUIRED, Problem::TOO_LONG, Problem::TOO_SHORT, Problem::INVALID_FORMAT, Problem::UNKNOWN_COUNTRY => 'polkurier_sylius.shipment_problem.' . $problem->code,
            default => 'polkurier_sylius.shipment_problem.invalid',
        };
    }
}
