<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\Problem;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequestValidator;

/**
 * Which recipient fields the admin changed in a shipment draft cannot be saved as typed (ADR-0014 W3-D5).
 *
 * Application layer rule shared by SaveShipmentDraft (which refuses the save) and the admin draft form (which shows
 * the error at the field). Only a changed field can block the save, and only for a bad format: too long, too short
 * or an invalid format, judged by ShipmentRequestValidator::validateRecipient() on the recipient the draft would send
 * (the order recipient with the changes applied), plus an empty street name when the street was changed (S3). A
 * missing required value is not blocking: it stays a draft problem, like an empty order field. A bad value the order
 * itself carries never blocks, because an unchanged field is not judged. Violations name the form field and the
 * problem code, never the value.
 *
 * @internal
 */
final class RecipientEditRules
{
    /** Codes that make a changed field unsavable; `required` (a missing value) stays a draft problem. */
    private const BLOCKING_CODES = [Problem::TOO_LONG, Problem::TOO_SHORT, Problem::INVALID_FORMAT];

    /** Validator path of a recipient field => form field name. */
    private const FIELDS = [
        'recipient.person' => 'person',
        'recipient.company' => 'company',
        'recipient.street' => 'street',
        'recipient.housenumber' => 'houseNumber',
        'recipient.flatnumber' => 'flatNumber',
        'recipient.postcode' => 'postcode',
        'recipient.city' => 'city',
        'recipient.phone' => 'phone',
        'recipient.email' => 'email',
    ];

    public function __construct(
        private readonly ShipmentRequestValidator $validator = new ShipmentRequestValidator(),
    ) {
    }

    /**
     * The blocking problems of the changed recipient fields.
     *
     * @param Party         $orderRecipient the recipient built from the order alone (InheritedDraftValues::$recipient)
     * @param RecipientEdit $changes        only the fields that differ from the order recipient, as returned by
     *                                      InheritedDraftValues::recipientChanges(); a non-null field counts as changed
     *
     * @return list<array{field: string, code: string}> one entry per field and code, in validator order after an
     *                                                  empty street name; `field` is the form field name (person,
     *                                                  company, street, houseNumber, flatNumber, postcode, city, phone,
     *                                                  email), `code` a Problem code (too_long, too_short,
     *                                                  invalid_format, or required for the empty street name);
     *                                                  [] when the changes can be saved
     */
    public function violations(Party $orderRecipient, RecipientEdit $changes): array
    {
        $changed = self::changedFields($changes);
        if ([] === $changed) {
            return [];
        }

        $violations = [];
        if (null !== $changes->street && '' === trim($changes->street->getStreet())) {
            $violations[] = ['field' => 'street', 'code' => Problem::REQUIRED];
        }

        $report = $this->validator->validateRecipient($changes->applyTo($orderRecipient));
        foreach ($report->getProblems() as $problem) {
            $field = self::FIELDS[$problem->path] ?? null;
            if (null === $field || !isset($changed[$field]) || !in_array($problem->code, self::BLOCKING_CODES, true)) {
                continue;
            }
            $violation = ['field' => $field, 'code' => $problem->code];
            if (!in_array($violation, $violations, true)) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    /**
     * @return array<string, true> form field names of the changed fields; a changed street covers its three parts
     */
    private static function changedFields(RecipientEdit $changes): array
    {
        $fields = array_filter([
            'person' => null !== $changes->person,
            'company' => null !== $changes->company,
            'street' => null !== $changes->street,
            'houseNumber' => null !== $changes->street,
            'flatNumber' => null !== $changes->street,
            'postcode' => null !== $changes->postcode,
            'city' => null !== $changes->city,
            'phone' => null !== $changes->phone,
            'email' => null !== $changes->email,
        ]);

        return array_map(static fn (): bool => true, $fields);
    }
}
