<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Http;

use Polkurier\SyliusPlugin\Application\Api\ApiOperation;
use Polkurier\SyliusPlugin\Application\Api\ConfigurationProblem;
use Polkurier\SyliusPlugin\Application\Api\Exception\ConfigurationException;
use Polkurier\SyliusPlugin\Domain\Api\ApiProfile;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;

/**
 * Decides whether a profile URL may receive requests from this installation.
 *
 * Profile URLs are editable in the admin panel (R3), so without a policy an administrator account
 * could point the plugin, and the stored token, at any internal host (SSRF). The policy compares
 * origins (scheme, host, port), not just host names: a default URL is allowed only with exactly its
 * own scheme and effective port, so the production host cannot be reached on another port or over
 * plain http. Extra hosts ("host" or "host:port"; no port means the default port of the scheme) are
 * the only ones that may use plain http, and only when the deployment opts in (local test servers).
 * Checked right before a client is built and, through violation(), by the admin form before a URL
 * is stored, independently of the active transport.
 *
 * @internal
 */
final class ApiUrlPolicy
{
    /** @var array<string, true> normalised origins of the default URLs */
    private readonly array $defaultOrigins;

    /** @var array<string, true> "host:port" of extra hosts, each valid for https and, when enabled, http */
    private readonly array $additionalAuthorities;

    /** @var array<string, true> every host name the policy knows, to tell a scheme problem from an unknown host */
    private readonly array $knownHosts;

    /**
     * @param array<array-key, string> $defaultUrls  default endpoint URLs, e.g. keyed by environment (allowed with their own scheme and port only)
     * @param list<string> $additionalAllowedHosts extra "host" or "host:port" entries, e.g. a local test server
     * @param bool         $allowInsecureHttp      whether http:// endpoints of the extra hosts are accepted
     */
    public function __construct(
        array $defaultUrls,
        array $additionalAllowedHosts = [],
        private readonly bool $allowInsecureHttp = false,
    ) {
        $origins = [];
        $known = [];
        foreach ($defaultUrls as $url) {
            $origin = ApiUrl::originOf($url);
            $host = ApiUrl::hostOf($url);
            if (null !== $origin && null !== $host) {
                $origins[$origin] = true;
                $known[rtrim($host, '.')] = true;
            }
        }

        $authorities = [];
        foreach ($additionalAllowedHosts as $entry) {
            // Without a port the entry stands for the default port of the scheme actually requested.
            $entry = strtolower(trim($entry));
            $position = strrpos($entry, ':');
            $host = rtrim(false === $position ? $entry : substr($entry, 0, $position), '.');
            if ('' === $host) {
                continue;
            }
            $known[$host] = true;
            $authorities[false === $position ? $host : $host . substr($entry, $position)] = true;
        }

        $this->defaultOrigins = $origins;
        $this->additionalAuthorities = $authorities;
        $this->knownHosts = $known;
    }

    /**
     * Refuses a profile right before a request would be sent to it.
     *
     * @param ApiProfile   $profile       profile about to be used
     * @param ApiOperation $operation     operation the request is for, reported in the exception
     * @param string       $correlationId identifier of the attempt, reported in the exception
     *
     * @throws ConfigurationException when the host is not allowed or plain http is not enabled
     */
    public function assertAllowed(ApiProfile $profile, ApiOperation $operation, string $correlationId): void
    {
        $problem = $this->violation($profile->getApiUrl());
        if (null !== $problem) {
            throw new ConfigurationException($operation, $correlationId, $problem);
        }
    }

    /**
     * Tells whether this installation may send requests to the URL, without needing credentials,
     * so the admin form can reject a URL before it is stored.
     *
     * @param string $apiUrl candidate endpoint URL
     *
     * @return ConfigurationProblem|null null when allowed; HostNotAllowed also for a structurally
     *                                   invalid URL, InsecureScheme for plain http when not enabled
     */
    public function violation(string $apiUrl): ?ConfigurationProblem
    {
        $origin = ApiUrl::originOf($apiUrl);
        if (null === $origin) {
            return ConfigurationProblem::HostNotAllowed;
        }

        $scheme = str_starts_with($origin, 'https://') ? 'https' : 'http';
        $authority = substr($origin, strlen($scheme) + 3);
        $isDefaultOrigin = isset($this->defaultOrigins[$origin]);
        $isHttp = 'http' === $scheme;

        if ($isHttp && !$this->allowInsecureHttp) {
            // A default URL that is itself http needs the flag at configuration time already.
            return isset($this->knownHosts[$this->hostOfAuthority($authority)])
                ? ConfigurationProblem::InsecureScheme
                : ConfigurationProblem::HostNotAllowed;
        }
        if ($isDefaultOrigin || $this->isAdditionalAuthority($authority, $scheme)) {
            return null;
        }

        return ConfigurationProblem::HostNotAllowed;
    }

    private function isAdditionalAuthority(string $authority, string $scheme): bool
    {
        if (isset($this->additionalAuthorities[$authority])) {
            return true;
        }

        // An entry without port allows the default port of the requested scheme only.
        $defaultPort = 'https' === $scheme ? '443' : '80';

        return str_ends_with($authority, ':' . $defaultPort) &&
            isset($this->additionalAuthorities[$this->hostOfAuthority($authority)]);
    }

    private function hostOfAuthority(string $authority): string
    {
        return substr($authority, 0, (int) strrpos($authority, ':'));
    }
}
