<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Twig;

use Polkurier\SyliusPlugin\Domain\Shipment\BankAccountMask;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Twig filter that masks a COD payout bank account number for lists and the draft page (ADR-0011
 * D7). A pure function of its input, so it needs no runtime service.
 *
 * @internal
 */
final class BankAccountExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('polkurier_sylius_mask_bank_account', $this->mask(...)),
        ];
    }

    /**
     * @param string|null $number account number in any notation; null when the account has none
     *
     * @return string masked number, empty for null
     */
    public function mask(?string $number): string
    {
        return null === $number ? '' : BankAccountMask::mask($number);
    }
}
