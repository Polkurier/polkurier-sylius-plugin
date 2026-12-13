<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Sanitizer;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\RefusalReason;

/**
 * Recognises the `create_order` refusals the API sends as a plain Polish text without any error code (ADR-0029).
 *
 * An allow-list of fully anchored templates, confirmed in the API code (api-contracts, section 6.5): the address
 * checks run before the order is saved, money is taken or a carrier is called, so a match proves nothing was
 * created. Anything else (carrier refusals that share the no-code shape, "unexpected error while creating the
 * order") matches nothing and stays uncertain. The patterns are linear: no nested quantifiers, bounded captures.
 * The text must already be cleaned (DisplayText::plainText()).
 *
 * Infrastructure sanitizer; used by SdkExceptionMapper.
 *
 * @internal
 */
final class RefusalTextClassifier
{
    private const POSTCODE = '(\d{2}-\d{3}|\d{5})';

    private const POSTCODE_UNKNOWN = '/^Kod pocztowy ' . self::POSTCODE . ' nie występuje w bazie kodów$/Du';

    /** The optional hint is "Najbliższe miejscowości to A, B lub C." or "Najbliższa miejscowość to A.". */
    private const CITY_POSTCODE_MISMATCH = '/^Miejscowość "([^"]{1,100})" jest nieprawidłowa dla kodu pocztowego ' . self::POSTCODE
        . '\.(?: Najbliższ(?:e miejscowości|a miejscowość) to [^\r\n]{1,300}\.)?$/Du';

    /**
     * @param ApiOperation $operation the call that was refused; only `create_order` has templates
     * @param string       $cleanText the cleaned API text; surrounding whitespace is ignored
     *
     * @return RefusalMatch|null the recognised refusal, or null when the text is not on the allow-list
     */
    public function classify(ApiOperation $operation, #[\SensitiveParameter] string $cleanText): ?RefusalMatch
    {
        if (ApiOperation::CreateOrder !== $operation) {
            return null;
        }
        $text = trim($cleanText);
        if ('' === $text || \strlen($text) > 1024) {
            return null;
        }

        if (1 === preg_match(self::POSTCODE_UNKNOWN, $text, $found)) {
            return new RefusalMatch(RefusalReason::PostcodeUnknown, true, ['postcode' => $found[1]]);
        }
        if (1 === preg_match(self::CITY_POSTCODE_MISMATCH, $text, $found)) {
            return new RefusalMatch(RefusalReason::CityPostcodeMismatch, true, ['city' => $found[1], 'postcode' => $found[2]]);
        }

        return null;
    }
}
