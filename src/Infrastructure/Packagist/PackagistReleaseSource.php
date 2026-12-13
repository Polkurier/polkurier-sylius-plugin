<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Packagist;

use Polkurier\SyliusPlugin\Application\Port\PluginReleaseSource;
use Polkurier\SyliusPlugin\Application\UpdateCheck\ReleaseSourceUnavailable;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lists the plugin's published versions from the public Packagist metadata (ADR-0023).
 *
 * Infrastructure adapter of the PluginReleaseSource port, used only under the `http` transport. It makes
 * one anonymous GET to a constant URL: no shop host, plugin version, channel or credentials leave the shop,
 * redirects are never followed, TLS is verified, time and size are bounded. The response is untrusted:
 * it is decoded with a depth limit and only the `version` strings of the plugin's own package are returned;
 * their validation is up to ReleaseVersion. Every failure becomes ReleaseSourceUnavailable with a short
 * kind label, never with response content.
 *
 * @internal
 */
final class PackagistReleaseSource implements PluginReleaseSource
{
    public const URL = 'https://repo.packagist.org/p2/polkurier/sylius-plugin.json';

    public const PACKAGE = 'polkurier/sylius-plugin';

    public const USER_AGENT = 'polkurier-sylius-plugin-update-check (+https://github.com/Polkurier/polkurier-sylius-plugin)';

    public const MAX_RESPONSE_BYTES = 1024 * 1024;

    private const TOTAL_TIMEOUT_SECONDS = 5.0;

    private const CONNECT_TIMEOUT_SECONDS = 3.0;

    private const MAX_JSON_DEPTH = 16;

    /**
     * @param HttpClientInterface $httpClient dedicated client of the update check (MockHttpClient in tests)
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * Fetches the version strings Packagist lists for the plugin.
     *
     * @return list<string> raw, still unvalidated version strings
     *
     * @throws ReleaseSourceUnavailable on any transport, status, size or format problem
     */
    public function publishedVersions(): array
    {
        try {
            $response = $this->httpClient->request('GET', self::URL, [
                'headers' => [
                    'User-Agent' => self::USER_AGENT,
                    'Accept' => 'application/json',
                    // Without an explicit value Symfony asks for gzip and inflates in PHP, so the size limit would
                    // see only the compressed size.
                    'Accept-Encoding' => 'identity',
                ],
                'max_redirects' => 0,
                'max_connect_duration' => self::CONNECT_TIMEOUT_SECONDS,
                'timeout' => self::TOTAL_TIMEOUT_SECONDS,
                'max_duration' => self::TOTAL_TIMEOUT_SECONDS,
                'verify_peer' => true,
                'verify_host' => true,
                'on_progress' => static function (int $downloaded, int $expected): void {
                    if ($downloaded > self::MAX_RESPONSE_BYTES || $expected > self::MAX_RESPONSE_BYTES) {
                        throw new \LengthException('Response exceeds the size limit.');
                    }
                },
            ]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                throw new ReleaseSourceUnavailable('status ' . $status);
            }
            $body = $response->getContent(false);
        } catch (ReleaseSourceUnavailable $error) {
            throw $error;
        } catch (\Throwable $error) {
            // A size abort thrown by on_progress arrives wrapped in a transport exception by the HTTP client.
            throw new ReleaseSourceUnavailable(match (true) {
                $error instanceof \LengthException, $error->getPrevious() instanceof \LengthException => 'too large',
                $error instanceof TimeoutExceptionInterface => 'timeout',
                default => 'network',
            });
        }

        return self::versionsOf($body);
    }

    /**
     * @return list<string>
     */
    private static function versionsOf(string $body): array
    {
        if (\strlen($body) > self::MAX_RESPONSE_BYTES) {
            throw new ReleaseSourceUnavailable('too large');
        }

        try {
            $decoded = json_decode($body, true, self::MAX_JSON_DEPTH, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ReleaseSourceUnavailable('malformed');
        }

        $entries = \is_array($decoded) && \is_array($decoded['packages'] ?? null) ? ($decoded['packages'][self::PACKAGE] ?? null) : null;
        if (!\is_array($entries) || !array_is_list($entries)) {
            throw new ReleaseSourceUnavailable('malformed');
        }

        $versions = [];
        foreach ($entries as $entry) {
            if (!\is_array($entry)) {
                throw new ReleaseSourceUnavailable('malformed');
            }
            if (\is_string($entry['version'] ?? null)) {
                $versions[] = $entry['version'];
            }
        }

        return $versions;
    }
}
