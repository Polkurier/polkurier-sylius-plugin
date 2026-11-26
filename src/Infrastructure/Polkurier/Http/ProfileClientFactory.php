<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http;

use GuzzleHttp\Psr7\HttpFactory;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the PSR-18 client the Polkurier SDK sends one profile's requests through.
 *
 * Uses the plugin's own Symfony HttpClient (never the application's global client, which may have
 * automatic retries that would replay create_order). Every client resolves the SDK's relative "/"
 * against the profile URL (the SDK requires its client factory to do so; without it the request
 * goes to the client's default host), never follows redirects (they would carry the token to
 * another host), verifies TLS, applies connect and total time limits and aborts oversized
 * responses (asks for an uncompressed body, so the size limit applies to the decoded bytes). Run ApiUrlPolicy before calling create().
 *
 * @internal
 */
final class ProfileClientFactory
{
    /** Upper bound for a response body; labels are the largest payload: 16 MiB of base64 is about 12 MiB of PDF (ADR-0015 Q8). */
    public const MAX_RESPONSE_BYTES = 16 * 1024 * 1024;

    /**
     * @param HttpClientInterface $httpClient            plugin HTTP client (MockHttpClient in tests)
     * @param float               $connectTimeoutSeconds limit for establishing the connection
     * @param float               $totalTimeoutSeconds   limit for the whole request
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly float $connectTimeoutSeconds,
        private readonly float $totalTimeoutSeconds,
    ) {
    }

    public function create(ApiProfile $profile): DispatchCountingClient
    {
        $client = $this->httpClient->withOptions([
            'base_uri' => $profile->getApiUrl() . '/',
            'max_redirects' => 0,
            'max_connect_duration' => $this->connectTimeoutSeconds,
            'timeout' => $this->totalTimeoutSeconds,
            'max_duration' => $this->totalTimeoutSeconds,
            'verify_peer' => true,
            'verify_host' => true,
            // Without an explicit Accept-Encoding Symfony asks for gzip and inflates in PHP, so the progress callback
            // would see only the compressed size and a gzip bomb could exhaust memory.
            'headers' => ['Accept-Encoding' => 'identity'],
            'on_progress' => static function (int $downloaded, int $expected): void {
                if ($downloaded > self::MAX_RESPONSE_BYTES || $expected > self::MAX_RESPONSE_BYTES) {
                    throw new ResponseTooLargeException('Polkurier response exceeds the size limit.');
                }
            },
        ]);
        $psr17 = new HttpFactory();

        return new DispatchCountingClient(new Psr18Client($client, $psr17, $psr17));
    }

    public function getTotalTimeoutSeconds(): float
    {
        return $this->totalTimeoutSeconds;
    }
}
