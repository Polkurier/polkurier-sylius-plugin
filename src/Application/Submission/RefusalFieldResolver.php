<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Submission;

use Polkurier\SyliusPlugin\Application\Api\RefusalReason;
use Polkurier\SyliusPlugin\Domain\Shipment\Party;
use Polkurier\SyliusPlugin\Domain\Shipment\ShipmentRequest;

/**
 * Tells which draft fields a recognised create_order refusal (ADR-0029) is about.
 *
 * The API's refusal text names the postcode (and city) but not the address it belongs to; the API checks the sender
 * first, so the text cannot tell sender from recipient. The resolver therefore compares the named postcode with the
 * postcodes of the frozen request's sender, recipient and label address and returns the draft field paths of every
 * address that carries it, in the vocabulary of the draft's validation problems (`sender.postcode`, `recipient.city`,
 * `cover_address.postcode`). Used by CreateShipment to fill AttemptFailure::$fieldPaths, so the draft page highlights
 * the fields. Pure: no I/O. The postcode and city values are only compared, never copied into the result.
 *
 * @internal
 */
final class RefusalFieldResolver
{
    /** Request parties checked, in the order the paths are returned: draft path prefix => getter. */
    private const PARTIES = ['sender' => 'getSender', 'recipient' => 'getRecipient', 'cover_address' => 'getCoverAddress'];

    private function __construct()
    {
    }

    /**
     * @param RefusalReason         $reason     recognised reason of the refusal
     * @param array<string, string> $parameters values the refusal template named (`postcode`, `city`)
     * @param ShipmentRequest       $request    the frozen request that was refused
     *
     * @return list<string> draft field paths of the addresses carrying the postcode; empty when none matches
     */
    public static function resolve(RefusalReason $reason, array $parameters, ShipmentRequest $request): array
    {
        $postcode = self::digits($parameters['postcode'] ?? '');
        if ('' === $postcode) {
            return [];
        }

        $paths = [];
        foreach (self::PARTIES as $prefix => $getter) {
            $party = $request->{$getter}();
            if (!$party instanceof Party || self::digits($party->getPostcode()) !== $postcode) {
                continue;
            }
            $paths[] = $prefix . '.postcode';
            if (RefusalReason::CityPostcodeMismatch === $reason) {
                $paths[] = $prefix . '.city';
            }
        }

        return $paths;
    }

    private static function digits(string $postcode): string
    {
        return preg_replace('/\D+/', '', $postcode) ?? '';
    }
}
