<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\ChannelSettingsOverview;
use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Application\Port\CredentialGaps;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;

/**
 * Checks per channel that the active environment's API profile is complete.
 *
 * One result per channel with settings: ok with the active environment and API host; an incomplete active profile is an
 * error when customers can reach a shipping method mapped in that channel (CredentialGaps, usable mappings only),
 * otherwise a warning. Mappings of a channel without any settings are reported as an error too. Reads stored columns
 * only, nothing is decrypted and no secret is printed.
 *
 * @internal
 */
final class ChannelSettingsCheck implements DiagnosticCheck
{
    public const ID_PREFIX = 'channel.';

    public function __construct(
        private readonly ChannelSettingsOverview $overview,
        private readonly CredentialGaps $gaps,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $usableGaps = [];
        foreach ($this->gaps->find(true) as $gap) {
            $usableGaps[$gap->channelCode] = ($usableGaps[$gap->channelCode] ?? 0) + 1;
        }

        $results = [];
        foreach ($this->overview->all() as $row) {
            $id = self::ID_PREFIX . $row->channelCode;
            $environment = ApiEnvironment::Production === $row->activeEnvironment ? 'production' : 'sandbox';
            $mappings = $usableGaps[$row->channelCode] ?? 0;
            unset($usableGaps[$row->channelCode]);

            if ($row->activeProfileComplete) {
                $results[] = new CheckResult($id, CheckStatus::Ok, sprintf(
                    'Channel %s: active environment %s, profile complete%s.',
                    $row->channelCode,
                    $environment,
                    null === $row->apiHost ? '' : sprintf(' (API host %s)', $row->apiHost),
                ));

                continue;
            }
            $results[] = new CheckResult(
                $id,
                $mappings > 0 ? CheckStatus::Error : CheckStatus::Warning,
                sprintf(
                    'Channel %s: the %s profile is incomplete (API URL, login or token missing)%s.',
                    $row->channelCode,
                    $environment,
                    $mappings > 0 ? sprintf('; %d shipping method mapping(s) cannot be used', $mappings) : '',
                ),
            );
        }

        foreach ($usableGaps as $channelCode => $mappings) {
            $results[] = new CheckResult(self::ID_PREFIX . $channelCode, CheckStatus::Error, sprintf(
                'Channel %s: no Polkurier settings, but %d shipping method mapping(s) exist.',
                $channelCode,
                $mappings,
            ));
        }

        if ([] === $results) {
            $results[] = new CheckResult(self::ID_PREFIX . '*', CheckStatus::Warning, 'No channel has Polkurier settings yet.');
        }

        return $results;
    }
}
