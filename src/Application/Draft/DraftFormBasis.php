<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Draft;

use Polkurier\SyliusPlugin\Domain\Shipment\AdditionalService;

/**
 * What a shipment draft form was prefilled with, per section, as short hashes (ADR-0014 D10, G1).
 *
 * The draft form always submits every field, and the save compares the submitted values with the values the draft
 * inherits when the form is posted. When the order or the channel changes between rendering the form and saving it,
 * untouched fields still carry the old values and would silently become overrides. The page therefore embeds the
 * basis of the values it was prefilled with (the effective DraftEdit of the draft plus the order recipient
 * fingerprint in the recipient section); the save recomputes the basis from the current draft and refuses the sections that
 * drifted. Two forms of the same stored version but different overrides also have different bases (no ABA).
 *
 * Pure value object of the application layer: built from a DraftEdit (by the Sylius admin adapter, from
 * ShipmentDraftFormData::fromDraft()->toDraftEdit()) and RecipientFingerprint, sent to the browser as a token. The token
 * carries only truncated sha256 digests, never address text or other personal data.
 *
 * @internal
 */
final class DraftFormBasis
{
    /** Upper bound of an accepted token; a real token is about 280 bytes. */
    public const TOKEN_MAX_BYTES = 512;

    /** Prefix and version of the token format. */
    private const PREFIX = 'g1';

    /** Length of a section hash: the first 16 hex characters of a sha256 digest. */
    private const HASH_LENGTH = 16;

    /**
     * @param array<string, string> $hashes section value => section hash, for every DraftSection
     */
    private function __construct(private readonly array $hashes)
    {
    }

    /**
     * Basis of a form prefilled with the given values.
     *
     * @param DraftEdit $prefill              effective values the form shows (or, on save, would show now)
     * @param string    $recipientFingerprint RecipientFingerprint of the order recipient data the form was built for, so
     *                                        a change of any order recipient field drifts the recipient section
     */
    public static function of(DraftEdit $prefill, string $recipientFingerprint): self
    {
        $hashes = [];
        foreach (DraftSection::cases() as $section) {
            $hashes[$section->value] = substr(
                hash('sha256', self::encode(self::parts($section, $prefill, $recipientFingerprint))),
                0,
                self::HASH_LENGTH,
            );
        }

        return new self($hashes);
    }

    /**
     * Reads a token embedded in a form page. Anything not produced by toToken() of this version is rejected.
     *
     * @param string|null $token submitted token, untrusted
     *
     * @return self|null null: missing, empty, wrong prefix/version, non-hex, missing or extra section, over TOKEN_MAX_BYTES
     */
    public static function fromToken(?string $token): ?self
    {
        if (null === $token || '' === $token || strlen($token) > self::TOKEN_MAX_BYTES) {
            return null;
        }

        $parts = explode(';', $token);
        if (self::PREFIX !== array_shift($parts) || count($parts) !== count(DraftSection::cases())) {
            return null;
        }

        $hashes = [];
        foreach ($parts as $part) {
            if (1 !== preg_match('/^([a-z_]+)=([0-9a-f]{16})$/D', $part, $match)) {
                return null;
            }
            $section = DraftSection::tryFrom($match[1]);
            if (null === $section || isset($hashes[$section->value])) {
                return null;
            }
            $hashes[$section->value] = $match[2];
        }

        return new self($hashes);
    }

    /**
     * The token the form page embeds.
     *
     * @return string "g1;sender=<16 hex>;recipient=<16 hex>;..." in DraftSection::cases() order
     */
    public function toToken(): string
    {
        $token = self::PREFIX;
        foreach (DraftSection::cases() as $section) {
            $token .= ';' . $section->value . '=' . $this->hashes[$section->value];
        }

        return $token;
    }

    /**
     * Sections whose values differ between this basis (computed now) and the one the form was rendered with.
     *
     * @param self $seen basis read from the submitted token
     *
     * @return list<DraftSection> sections whose hash differs, in DraftSection::cases() order; [] = same basis
     */
    public function driftFrom(self $seen): array
    {
        return array_values(array_filter(
            DraftSection::cases(),
            fn (DraftSection $section): bool => $this->hashes[$section->value] !== $seen->hashes[$section->value],
        ));
    }

    /**
     * The values one section of the form shows, in a fixed shape (a null part marks an inherited value).
     *
     * @return list<mixed>
     */
    private static function parts(DraftSection $section, DraftEdit $edit, string $recipientFingerprint): array
    {
        return match ($section) {
            DraftSection::Sender => [$edit->senderId],
            DraftSection::Recipient => [self::recipient($edit->recipient), $recipientFingerprint],
            DraftSection::Parcel => [
                $edit->shipmentType?->value,
                null === $edit->parcels ? null : array_map(static fn (ParcelOverride $parcel): array => [
                    $parcel->lengthCm,
                    $parcel->widthCm,
                    $parcel->heightCm,
                    $parcel->weightGrams,
                    $parcel->amount,
                    $parcel->packType->value,
                ], $edit->parcels),
            ],
            DraftSection::Description => [$edit->description],
            DraftSection::Service => [$edit->serviceCode],
            DraftSection::AdditionalServices => [self::services($edit->additionalServices)],
            DraftSection::AdditionalFields => [self::fields($edit->additionalFields)],
            DraftSection::Cod => [null === $edit->cod ? null : [$edit->cod->enabled, $edit->cod->amountMinor, $edit->cod->bankAccountId, $edit->cod->settlement?->value, $edit->cod->return?->value]],
            DraftSection::Insurance => [$edit->insuranceMinor],
            DraftSection::CoverAddress => [null === $edit->coverAddress ? null : [$edit->coverAddress->enabled, $edit->coverAddress->addressId]],
        };
    }

    /**
     * Every recipient field of the edit in a fixed order, a null marking an inherited field, so an inherited field and
     * an empty one (e.g. explicitly no company) stay distinguishable.
     *
     * @return list<mixed>|null null when the recipient inherits every field
     */
    private static function recipient(?RecipientEdit $recipient): ?array
    {
        if (null === $recipient || $recipient->isEmpty()) {
            return null;
        }
        $street = $recipient->street;

        return [
            $recipient->person,
            $recipient->company,
            null === $street ? null : [$street->getStreet(), $street->getHouseNumber(), $street->getFlatNumber()],
            $recipient->postcode,
            $recipient->city,
            $recipient->phone,
            $recipient->email,
            $recipient->streetSplitConfirmed,
        ];
    }

    /**
     * The chosen services in whitelist order without duplicates, so the order of ticking does not matter.
     *
     * @param list<AdditionalService>|null $services
     *
     * @return list<string>|null
     */
    private static function services(?array $services): ?array
    {
        if (null === $services) {
            return null;
        }

        return array_values(array_map(
            static fn (AdditionalService $service): string => $service->value,
            array_filter(AdditionalService::cases(), static fn (AdditionalService $service): bool => in_array($service, $services, true)),
        ));
    }

    /**
     * The carrier fields as name/value pairs sorted by name, so the submitted order does not matter.
     *
     * @param array<string, string> $fields
     *
     * @return list<array{string, string}>
     */
    private static function fields(array $fields): array
    {
        $pairs = [];
        foreach ($fields as $name => $value) {
            $pairs[(string) $name] = [(string) $name, $value];
        }
        ksort($pairs, \SORT_STRING);

        return array_values($pairs);
    }

    /**
     * Type- and length-prefixed serialization: unambiguous (null, 0, false, '' and [] all differ, no part can shift
     * into its neighbour) and byte-exact, so it never fails on text that is not valid UTF-8.
     */
    private static function encode(mixed $part): string
    {
        return match (true) {
            null === $part => 'n;',
            is_bool($part) => 'b:' . ($part ? '1' : '0') . ';',
            is_int($part) => 'i:' . $part . ';',
            is_string($part) => 's:' . strlen($part) . ':' . $part . ';',
            is_array($part) => 'a:' . count($part) . ':{' . implode('', array_map(self::encode(...), $part)) . '}',
            default => throw new \LogicException('Unsupported draft form basis part: ' . get_debug_type($part)),
        };
    }
}
