<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Shipment;

/**
 * Splits the single Sylius street line into street, house number and flat number (ADR-0011, D2).
 *
 * Polish addresses put the numbers last: `ul. 3 Maja 12`, `al. Jana Pawła II 15/3`,
 * `Os. Tysiąclecia 5 m. 12`, `Rynek 1`. The splitter reads the trailing number group and reports the
 * result as confident only when the form is unambiguous. Anything else — no number, a number in front
 * (`12 Baker Street`), a range (`12-14`, `123/125`), a number longer than the wire limit — is returned
 * as an unconfident proposal for the admin to check. It never invents parts and never drops text.
 *
 * @internal
 */
final class StreetAddressSplitter
{
    private const NUMBER = '\d+(?:\s?[A-Za-z](?![A-Za-z]))?';

    /**
     * @param string $line street line as entered in the Sylius address
     *
     * @return StreetSplit the proposed parts and whether they can be used without review
     */
    public function split(string $line): StreetSplit
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $line));
        if ('' === $line) {
            return new StreetSplit(new StreetAddress(''), false);
        }

        $trailing = '/^(?<street>.*?\S)\s+(?<house>' . self::NUMBER . '(?:-' . self::NUMBER . ')?)'
            . '(?:\s*(?:,\s*)?(?:\/|(?:m|lok|lokal|apt)\.?\s)\s*(?<flat>' . self::NUMBER . '))?\z/iu';
        if (1 === preg_match($trailing, $line, $matches)) {
            $street = rtrim($matches['street'], ' ,');
            $house = str_replace(' ', '', strtoupper($matches['house']));
            $flat = str_replace(' ', '', strtoupper($matches['flat'] ?? ''));

            return new StreetSplit(
                new StreetAddress($street, $house, $flat),
                $this->isConfident($street, $house, $flat),
            );
        }

        $leading = '/^(?<house>' . self::NUMBER . ')\s+(?<street>\D.*)\z/u';
        if (1 === preg_match($leading, $line, $matches)) {
            return new StreetSplit(
                new StreetAddress($matches['street'], str_replace(' ', '', strtoupper($matches['house']))),
                false,
            );
        }

        return new StreetSplit(new StreetAddress($line), false);
    }

    private function isConfident(string $street, string $house, string $flat): bool
    {
        if (1 !== preg_match('/\p{L}/u', $street) || str_contains($house, '-')) {
            return false;
        }
        if (strlen($house) > WireLimits::HOUSE_NUMBER_MAX_LENGTH || strlen($flat) > WireLimits::FLAT_NUMBER_MAX_LENGTH) {
            return false;
        }

        // `123/125` is more often a building range than house 123, flat 125.
        return !('' !== $flat && strlen($house) >= 3 && strlen($flat) >= 3);
    }
}
