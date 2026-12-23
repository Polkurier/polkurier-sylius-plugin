<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\PackType;
use Polkurier\SyliusPlugin\Domain\Shipment\WireLimits;
use Symfony\Component\Form\FormError;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * New layout of the submitted parcel rows of a shipment draft after an "add" or "remove" row button (ADR-0014 W5-D1,
 * W5-D6, W7d, W7e).
 *
 * Sylius admin layer, shared by the two paths of the row buttons: UpdateShipmentDraftAction (the full form POST, the
 * fallback without JavaScript) and ShipmentDraftParcelsComponent (the live island). Works on the raw submitted rows
 * only: it reads no draft, saves nothing and calls no API. A new row has empty dimensions and weight, amount 1 and the
 * pack type of the last row; a row is not added at WireLimits::PARCEL_MAX_ROWS (limitReached instead); the only row is
 * not removed. focusRow is the row whose first field gets the keyboard focus (W7d-D2), null for the add button.
 *
 * @internal
 */
final readonly class ParcelRowLayout
{
    /**
     * @param list<mixed> $rows the rows after the change, untrusted values
     */
    private function __construct(
        public array $rows,
        public bool $limitReached,
        public ?int $focusRow,
    ) {
    }

    /**
     * The submitted rows as a list of at most WireLimits::PARCEL_MAX_ROWS + 1 entries, like the PRE_SUBMIT listener of
     * ShipmentDraftType, so a huge submission costs nothing; anything but an array is no rows.
     *
     * @param mixed $rows the submitted `parcels` value, untrusted
     *
     * @return list<mixed>
     */
    public static function bounded(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_slice($rows, 0, WireLimits::PARCEL_MAX_ROWS + 1)) : [];
    }

    /**
     * Adds a new row (W5-D6) unless the list already has WireLimits::PARCEL_MAX_ROWS rows; the new row gets the focus.
     *
     * @param list<mixed> $rows bounded submitted rows, see bounded()
     */
    public static function add(array $rows): self
    {
        if (count($rows) >= WireLimits::PARCEL_MAX_ROWS) {
            return new self($rows, true, null);
        }
        $rows[] = self::newRow($rows);

        return new self($rows, false, count($rows) - 1);
    }

    /**
     * Removes the row at the index, unless it is the only row or there is no such row; the add button gets the focus.
     *
     * @param list<mixed> $rows  bounded submitted rows, see bounded()
     * @param int         $index zero-based index of the row to remove
     */
    public static function remove(array $rows, int $index): self
    {
        if (count($rows) > 1 && array_key_exists($index, $rows)) {
            unset($rows[$index]);
            $rows = array_values($rows);
        }

        return new self($rows, false, null);
    }

    /**
     * The error shown at the parcel list when a row was not added at the limit (W5-D3); the message is translated here
     * because the form error is added after validation and not translated by the form.
     */
    public static function limitError(TranslatorInterface $translator): FormError
    {
        $max = ['%max%' => (string) WireLimits::PARCEL_MAX_ROWS];

        return new FormError(
            $translator->trans('polkurier_sylius.shipment_draft_form.parcels_too_many', $max, 'validators'),
            'polkurier_sylius.shipment_draft_form.parcels_too_many',
            $max,
        );
    }

    /**
     * The submitted values of a new parcel row (W5-D6): dimensions and weight empty, amount 1, the pack type of the last
     * row (the standard one when there is none or it is not a string; the form refuses an unknown value).
     *
     * @param list<mixed> $rows the submitted rows, untrusted
     *
     * @return array<string, string>
     */
    private static function newRow(array $rows): array
    {
        $last = [] === $rows ? null : $rows[count($rows) - 1];
        $packType = is_array($last) && is_string($last['packType'] ?? null) ? $last['packType'] : PackType::Standard->value;

        return ['lengthCm' => '', 'widthCm' => '', 'heightCm' => '', 'weight' => '', 'amount' => '1', 'packType' => $packType];
    }
}
