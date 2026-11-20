<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;

/**
 * Decides whether a profile URL may receive requests from this installation.
 *
 * Profile URLs are editable in the admin panel (R3), so without a policy an administrator account
 * could point the plugin, and the stored token, at any internal host (SSRF). Only hosts of the
 * configured default URLs plus explicitly listed extra hosts are allowed, and plain http only when
 * the deployment opts in (local test servers). Checked right before a client is built.
 */
final class ApiUrlPolicy
{
    /** @var array<string, true> */
    private readonly array $allowedHosts;

    /**
     * @param array<array-key, string> $defaultUrls  default endpoint URLs, e.g. keyed by environment (their hosts are allowed)
     * @param list<string> $additionalAllowedHosts extra host names, e.g. a local test server
     * @param bool         $allowInsecureHttp      whether http:// endpoints are accepted
     */
    public function __construct(
        array $defaultUrls,
        array $additionalAllowedHosts = [],
        private readonly bool $allowInsecureHttp = false,
    ) {
        $hosts = [];
        foreach ($defaultUrls as $url) {
            $host = parse_url($url, \PHP_URL_HOST);
            if (is_string($host) && '' !== $host) {
                $hosts[strtolower($host)] = true;
            }
        }
        foreach ($additionalAllowedHosts as $host) {
            $hosts[strtolower(trim($host))] = true;
        }
        unset($hosts['']);
        $this->allowedHosts = $hosts;
    }

    /**
     * @throws ConfigurationException when the host is not allowed or plain http is not enabled
     */
    public function assertAllowed(ApiProfile $profile, ApiOperation $operation, string $correlationId): void
    {
        if (!isset($this->allowedHosts[$profile->getHost()])) {
            throw new ConfigurationException($operation, $correlationId, ConfigurationProblem::HostNotAllowed);
        }
        if (!$this->allowInsecureHttp && !str_starts_with(strtolower($profile->getApiUrl()), 'https://')) {
            throw new ConfigurationException($operation, $correlationId, ConfigurationProblem::InsecureScheme);
        }
    }
}
