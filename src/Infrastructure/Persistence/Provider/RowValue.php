<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Persistence\Provider;

/**
 * Reads and writes the column values of `polkurier_shipment` and `polkurier_shipment_attempt` (ADR-0013) the way
 * DoctrineShipmentSubmissionStore and its collaborators have always done.
 *
 * Infrastructure helper of the submission store facade: DoctrineShipmentSubmissionStore, ShipmentAttemptWriter,
 * DoctrineShipmentStatusStore, DoctrineShipmentLabelStore and DoctrineBankAccountVerificationStore share it, so the
 * tolerant reads (an unreadable text or date is empty or null) and the stored date format cannot drift apart. The backlog
 * counters of DoctrineAutoShipStore and DoctrineStatusEmailStore use its integers. The coercion helpers of the other
 * Doctrine* classes have their own semantics and deliberately do not use it.
 *
 * @internal
 */
final class RowValue
{
    /** Format of every date column the store writes. */
    public const DATE_FORMAT = 'Y-m-d H:i:s';

    private function __construct()
    {
    }

    /**
     * A text column, or an empty string for anything that is not a string (NULL included).
     *
     * @param mixed $value the value the driver returned
     *
     * @return string the text, or '' when it is not one
     */
    public static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * A date column, or null when it is NULL or cannot be parsed (written outside the plugin).
     *
     * @param mixed $value the value the driver returned
     *
     * @return \DateTimeImmutable|null the date in the application's time zone, or null when unreadable
     */
    public static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A nullable integer column.
     *
     * @param mixed $value the value the driver returned
     *
     * @return int|null null for NULL, the integer otherwise
     *
     * @throws \UnexpectedValueException when a non-NULL value is not numeric
     */
    public static function integerOrNull(mixed $value): ?int
    {
        return null === $value ? null : self::integer($value);
    }

    /**
     * A column the schema declares integer, as int whatever the driver returns (int or numeric string).
     *
     * @param mixed $value the value the driver returned
     *
     * @return int the integer value
     *
     * @throws \UnexpectedValueException when the value is not numeric
     */
    public static function integer(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('Expected an integer column value.');
        }

        return (int) $value;
    }

    /**
     * A date as stored: in the application's time zone, as every date the plugin writes (API dates carry their own
     * offset).
     *
     * @param \DateTimeImmutable $date the date to store
     *
     * @return string the date in DATE_FORMAT
     */
    public static function stored(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(self::DATE_FORMAT);
    }
}
