<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Grid;

use Polkurier\SyliusPlugin\Application\BankAccountVerification\VerificationAvailability;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;
use Polkurier\SyliusPlugin\Sylius\Twig\Component\LiveSessionRelease;
use Sylius\Bundle\GridBundle\Builder\Action\CreateAction;
use Sylius\Bundle\GridBundle\Builder\Action\DeleteAction;
use Sylius\Bundle\GridBundle\Builder\Action\UpdateAction;
use Sylius\Bundle\GridBundle\Builder\Field\StringField;
use Sylius\Bundle\GridBundle\Builder\Field\TwigField;
use Sylius\Bundle\GridBundle\Builder\Filter\EntityFilter;
use Sylius\Bundle\GridBundle\Builder\GridBuilderInterface;
use Sylius\Component\Grid\Attribute\AsGrid;

/**
 * Admin list of per-channel COD payout bank accounts (slice P7): name, channel, the masked number,
 * the default marker and the "Verification" column of the payout account verification (ADR-0022), filterable by
 * channel. The full number is never rendered in the list (ADR-0011 D7); it is visible only on the edit form. Rows
 * come from the repository's list query with the channel joined, so the list costs one query.
 *
 * Sylius builds the grid on every request, so the verification column is added only while Polkurier reports the
 * verification as active for at least one channel with Polkurier settings (ADR-0022 D4). That costs one query for
 * the channels and at most one `get_system_info` per channel, memoized by VerificationAvailability and shared with
 * the column's cells. Before the first such live read the session lock is released (ADR-0019 PERF-07), so other admin
 * requests of the same user do not wait for the API; nothing is cached, the flag is still read on every view.
 *
 * @internal
 */
#[AsGrid(resourceClass: '%polkurier_sylius.model.bank_account.class%', name: self::NAME)]
final class BankAccountGrid
{
    public const NAME = 'polkurier_sylius_admin_bank_account';

    /**
     * @param class-string                                                 $channelClass    resource model class of Sylius channels, for the filter
     * @param VerificationAvailability                                     $availability    live verification flag per channel, memoized per request
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $channelSettings channels with Polkurier settings, judged for the column
     * @param LiveSessionRelease|null                                      $sessionRelease  releases the session lock before a live read; null = no release
     */
    public function __construct(
        private readonly string $channelClass,
        private readonly VerificationAvailability $availability,
        private readonly ChannelSettingsRepositoryInterface $channelSettings,
        private readonly ?LiveSessionRelease $sessionRelease = null,
    ) {
    }

    public function __invoke(GridBuilderInterface $gridBuilder): void
    {
        $gridBuilder
            ->setRepositoryMethod('createListQueryBuilder')
            ->addOrderBy('channel', 'asc')
            ->addOrderBy('name', 'asc')
            ->withFields(
                StringField::create('name')
                    ->setLabel('sylius.ui.name')
                    ->setSortable(true),
                TwigField::create('channel', '@PolkurierSyliusPlugin/admin/shared/grid/field/name_with_code.html.twig')
                    ->setLabel('sylius.ui.channel')
                    ->setSortable(true, 'channel.name'),
                TwigField::create('number', '@PolkurierSyliusPlugin/admin/bank_account/grid/field/number.html.twig')
                    ->setLabel('polkurier_sylius.ui.bank_account_number'),
                TwigField::create('default', '@SyliusAdmin/shared/grid/field/boolean.html.twig')
                    ->setLabel('polkurier_sylius.ui.default'),
            )
            ->withFilters(
                EntityFilter::create('channel', $this->channelClass, fields: ['channel.id'])
                    ->setLabel('sylius.ui.channel'),
            )
            ->withMainActions(
                CreateAction::create(),
            )
            ->withItemActions(
                UpdateAction::create(),
                DeleteAction::create(),
            );

        if ($this->verificationIsActive()) {
            $gridBuilder->addField(
                TwigField::create('verification', '@PolkurierSyliusPlugin/admin/bank_account/grid/field/verification.html.twig')
                    ->setPath('.')
                    ->setLabel('polkurier_sylius.ui.bank_account_verification'),
            );
        }
    }

    private function verificationIsActive(): bool
    {
        $codes = [];
        foreach ($this->channelSettings->findConfiguredChannels() as $channel) {
            $code = $channel->getCode();
            if (null !== $code) {
                $codes[] = $code;
            }
        }

        foreach ($codes as $code) {
            if (!$this->availability->isResolved($code)) {
                $this->sessionRelease?->release();

                break;
            }
        }

        return $this->availability->enabledForAny($codes);
    }
}
