<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Presenter;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Formats a price in minor units for the admin UI (decimal with two places, no grouping, no currency).
 *
 * Shared by the presenters that show Polkurier prices (DraftQuotePresenter, ServiceComparisonPresenter) so the
 * format lives in one place. The decimal separator follows the language of the translator's locale.
 *
 * @internal
 */
final class MoneyFormatter
{
    /** Languages that write the decimal separator as a comma. */
    private const COMMA_LANGUAGES = ['pl', 'de', 'fr', 'es', 'it', 'pt', 'nl', 'cs', 'sk', 'ru', 'uk'];

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * Minor units as a decimal with two places and no grouping. The decimal separator follows the
     * language of the translator's locale from a small map: NumberFormatter is not used because the
     * container's ICU build lacks the data of most locales and would silently fall back to English.
     *
     * @param int $minor amount in minor units (grosze)
     */
    public function format(int $minor): string
    {
        $language = strtolower(substr($this->translator->getLocale(), 0, 2));

        return number_format($minor / 100, 2, \in_array($language, self::COMMA_LANGUAGES, true) ? ',' : '.', '');
    }
}
