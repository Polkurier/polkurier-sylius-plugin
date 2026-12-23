<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Sylius\Admin\Controller;

use Polkurier\SyliusPlugin\Application\Connection\StoredConnectionCheck;
use Polkurier\SyliusPlugin\Application\Doctor\Check\ChannelSettingsCheck;
use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\RunDiagnostics;
use Polkurier\SyliusPlugin\Application\Health\BuildIntegrationHealthReport;
use Polkurier\SyliusPlugin\Application\Port\ConnectionCheckStore;
use Polkurier\SyliusPlugin\Domain\Api\ApiEnvironment;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Entity\ChannelSettingsInterface;
use Polkurier\SyliusPlugin\Infrastructure\Persistence\Repository\ChannelSettingsRepositoryInterface;
use Sylius\Component\Channel\Model\ChannelInterface;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

/**
 * Admin page "Integration health" (R9 S5, ADR-0018): the read-only dashboard of the status sync, the API host
 * circuit breaker and the shipments that need attention.
 *
 * GET only. Administrator access comes from the `polkurier_sylius_admin_` route prefix (AdminRouteAccessListener).
 * The optional `?channel=CODE` filter must name an existing channel, otherwise the page answers 404 and the value is
 * never echoed. The page shows only technical data (no recipient data, no tokens, no account key) but reflects the
 * state of the integration, so the response is private and no-store. Besides the default hosts it passes the
 * non-secret API hosts of the saved profiles to the report; no token is read or decrypted.
 *
 * The "Configuration check" card (R9 S6) runs the same offline diagnostics as `polkurier:diagnose` (without the
 * shared-stores requirement). Rows are shown under a translated label per check id; the English message is passed on
 * as technical detail, except for the encryption key check, whose message holds the key file path.
 *
 * The "Last connection test" card (R9 S8) lists the stored result per channel with settings and environment; it reads
 * the database only and never runs a test.
 *
 * @internal
 */
final class IntegrationHealthAction
{
    /** Translation key suffix (under `configuration_check.check.`) per global check id. */
    private const CHECK_LABELS = [
        'transport.mode' => 'transport_mode',
        'api.url_policy' => 'api_url_policy',
        'encryption.key' => 'encryption_key',
        'status_sync.cron' => 'status_sync',
        'status_sync.backlog' => 'status_sync_backlog',
        'auto_ship.backlog' => 'auto_ship_backlog',
        'status_email.backlog' => 'status_email_backlog',
        'store.lock' => 'store_lock',
        'store.rate_limit_cache' => 'store_rate_limit_cache',
        'store.checkout_cache' => 'store_checkout_cache',
        'store.carrier_catalog_cache' => 'store_carrier_catalog_cache',
        'plugin.version' => 'plugin_version',
        'bulk.request_time' => 'bulk_request_time',
    ];

    /** Checks whose English message must not reach the web UI (the encryption key check prints the key file path). */
    private const HIDDEN_MESSAGE_IDS = ['encryption.key'];

    /**
     * @param ChannelRepositoryInterface<ChannelInterface>                  $channelRepository
     * @param ChannelSettingsRepositoryInterface<ChannelSettingsInterface> $settingsRepository
     */
    public function __construct(
        private readonly BuildIntegrationHealthReport $buildReport,
        private readonly RunDiagnostics $runDiagnostics,
        private readonly ChannelRepositoryInterface $channelRepository,
        private readonly ChannelSettingsRepositoryInterface $settingsRepository,
        private readonly ConnectionCheckStore $connectionChecks,
        private readonly Environment $twig,
        private readonly string $transport,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $channelCode = $request->query->get('channel');
        if (null !== $channelCode && (!\is_string($channelCode) || null === $this->channelRepository->findOneBy(['code' => $channelCode]))) {
            throw new NotFoundHttpException();
        }

        $channels = $this->channelRepository->findAll();
        $report = $this->buildReport->build($channelCode, $this->profileHosts());

        $response = new Response($this->twig->render('@PolkurierSyliusPlugin/admin/integration_health/show.html.twig', [
            'report' => $report,
            'transport' => $this->transport,
            'channels' => $channels,
            'selected_channel' => $channelCode,
            'diagnostics' => $this->diagnosticsView($channelCode),
            'connection_checks' => $this->connectionChecksView($channelCode),
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Diagnostics rows for the card: the worst status over the shown rows plus one view row per result. With a channel
     * filter only that channel's `channel.*` rows remain next to the global ones.
     *
     * @return array{worst: string, rows: list<array{id: string, label_key: string|null, channel: string|null, status: string, message: string|null}>}
     */
    private function diagnosticsView(?string $channelCode): array
    {
        $rows = [];
        $worst = CheckStatus::Ok;
        foreach (($this->runDiagnostics)()->results as $result) {
            $channel = $this->channelOf($result);
            if (null !== $channelCode && null !== $channel && '*' !== $channel && $channel !== $channelCode) {
                continue;
            }
            if ($result->status->severity() > $worst->severity()) {
                $worst = $result->status;
            }
            $rows[] = [
                'id' => $result->id,
                'label_key' => null !== $channel ? ('*' === $channel ? 'channel_none' : 'channel') : (self::CHECK_LABELS[$result->id] ?? null),
                'channel' => '*' === $channel ? null : $channel,
                'status' => $result->status->value,
                'message' => !\in_array($result->id, self::HIDDEN_MESSAGE_IDS, true) ? $result->message : null,
            ];
        }

        return ['worst' => $worst->value, 'rows' => $rows];
    }

    /**
     * Rows of the "Last connection test" card: one per channel with settings and environment, in channel order. A
     * result is read per channel and environment (two light queries each), which is fine for the handful of channels
     * of a shop; null means no current result.
     *
     * @return list<array{channel: string, environment: string, check: StoredConnectionCheck|null}>
     */
    private function connectionChecksView(?string $channelCode): array
    {
        $rows = [];
        foreach ($this->settingsRepository->findConfiguredChannels() as $channel) {
            $code = $channel->getCode();
            if (null === $code || (null !== $channelCode && $code !== $channelCode)) {
                continue;
            }
            foreach (ApiEnvironment::cases() as $environment) {
                $rows[] = ['channel' => $code, 'environment' => $environment->value, 'check' => $this->connectionChecks->last($code, $environment)];
            }
        }

        return $rows;
    }

    /** Channel code of a `channel.<code>` result, `*` for the "no settings at all" row, null for a global check. */
    private function channelOf(CheckResult $result): ?string
    {
        return str_starts_with($result->id, ChannelSettingsCheck::ID_PREFIX) ? substr($result->id, \strlen(ChannelSettingsCheck::ID_PREFIX)) : null;
    }

    /**
     * API hosts of the saved profiles (URLs only, never tokens), so a breaker opened for a custom host is visible.
     *
     * @return list<string>
     */
    private function profileHosts(): array
    {
        $hosts = [];
        foreach ($this->settingsRepository->findAll() as $settings) {
            foreach (ApiEnvironment::cases() as $environment) {
                $url = $settings->getProfile($environment)->getApiUrl();
                $host = null === $url ? null : ApiUrl::hostOf($url);
                if (null !== $host) {
                    $hosts[] = $host;
                }
            }
        }

        return array_values(array_unique($hosts));
    }
}
