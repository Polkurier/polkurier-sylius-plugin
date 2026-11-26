<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Validator;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;
use Polkurier\SyliusPlugin\Domain\Shipment\StreetAddress;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\CoverAddressInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Runs the domain party rules on a CoverAddressInterface (country fixed to PL) and reports each error on
 * the form field it concerns.
 *
 * The rules are the sender rules of ShipmentRequestValidator::validateSender() except the joined street
 * length, which is checked here against the longer limit of the `cover_address` block
 * (WireLimits::COVER_STREET_MAX_LENGTH). Violations use the entity property paths. Domain problems carry
 * only a path and a code, never the value, so the violations contain no personal data.
 *
 * @internal
 */
final class ValidCoverAddressValidator extends ConstraintValidator
{
    /** Domain problem path to the property (form field) it is reported on. */
    private const PROPERTIES = [
        'sender.person' => 'person',
        'sender.company' => 'company',
        'sender.street' => 'street',
        'sender.housenumber' => 'houseNumber',
        'sender.flatnumber' => 'flatNumber',
        'sender.postcode' => 'postcode',
        'sender.city' => 'city',
        'sender.email' => 'email',
        'sender.phone' => 'phone',
    ];

    public function __construct(
        private readonly ShipmentRequestValidator $shipmentRequestValidator = new ShipmentRequestValidator(),
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidCoverAddress) {
            throw new UnexpectedTypeException($constraint, ValidCoverAddress::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof CoverAddressInterface) {
            throw new UnexpectedValueException($value, CoverAddressInterface::class);
        }

        $address = new StreetAddress($value->getStreet() ?? '', $value->getHouseNumber() ?? '', $value->getFlatNumber() ?? '');
        $party = new Party(
            $value->getPerson() ?? '',
            $address,
            $value->getPostcode() ?? '',
            $value->getCity() ?? '',
            'PL',
            $value->getEmail() ?? '',
            $value->getPhone() ?? '',
            $value->getCompany() ?? '',
        );

        foreach ($this->shipmentRequestValidator->validateSender($party)->getErrors() as $problem) {
            // The sender street limit (35) is tighter than the cover address one; checked below.
            if ('sender.street' === $problem->path && Problem::TOO_LONG === $problem->code) {
                continue;
            }
            $builder = $this->context->buildViolation(self::messageFor($problem));
            if (isset(self::PROPERTIES[$problem->path])) {
                $builder->atPath(self::PROPERTIES[$problem->path]);
            }
            $builder->addViolation();
        }

        if (mb_strlen($address->joined()) > WireLimits::COVER_STREET_MAX_LENGTH) {
            $this->context->buildViolation('polkurier_sylius.shipment_problem.too_long')->atPath('street')->addViolation();
        }
    }

    private static function messageFor(Problem $problem): string
    {
        if ('sender.postcode' === $problem->path && Problem::INVALID_FORMAT === $problem->code) {
            return 'polkurier_sylius.shipment_problem.postcode_invalid_format';
        }

        return match ($problem->code) {
            Problem::REQUIRED, Problem::TOO_LONG, Problem::TOO_SHORT, Problem::INVALID_FORMAT => 'polkurier_sylius.shipment_problem.' . $problem->code,
            default => 'polkurier_sylius.shipment_problem.invalid',
        };
    }
}
