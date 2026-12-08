<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\ChannelSettingsOverview;
use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\CodMappingOverview;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;

/**
 * Reports per channel whether any payment method is marked as cash on delivery.
 *
 * One result per channel with Polkurier settings: ok with the number of mappings, a warning when there is none, because
 * orders paid on delivery then get no COD in the draft. Channels without settings are left to
 * ChannelSettingsCheck. Reads stored mappings only.
 *
 * @internal
 */
final class CodMappingCheck implements DiagnosticCheck
{
    public const ID_PREFIX = 'cod.';

    public function __construct(
        private readonly ChannelSettingsOverview $settings,
        private readonly CodMappingOverview $mappings,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $rows = $this->settings->all();
        if ([] === $rows) {
            return [];
        }

        $counts = $this->mappings->countByChannel();
        $results = [];
        foreach ($rows as $row) {
            $id = self::ID_PREFIX . $row->channelCode;
            $count = $counts[$row->channelCode] ?? 0;
            $results[] = 0 === $count
                ? new CheckResult($id, CheckStatus::Warning, 'No payment method is marked as cash on delivery: orders paid on delivery get no COD in the draft and are created only after an explicit acknowledgement (Polkurier → Cash on delivery).')
                : new CheckResult($id, CheckStatus::Ok, sprintf('%d payment method(s) marked as cash on delivery.', $count));
        }

        return $results;
    }
}
