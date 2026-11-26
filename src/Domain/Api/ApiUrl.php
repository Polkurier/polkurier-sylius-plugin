<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Api;

/**
 * Structural rule for Polkurier endpoint URLs, shared by the ApiProfile value object and the
 * admin form validation so a URL accepted in the panel is always one a profile can be built from.
 *
 * A valid endpoint is an absolute http(s) URL with a host and nothing but an optional root path:
 * no userinfo (credentials in URLs end up in logs), no query or fragment (requests always go to
 * "<url>/"). Whether the host and scheme are allowed is a deployment policy, not checked here.
 *
 * @internal
 */
final class ApiUrl
{
    private function __construct()
    {
    }

    /**
     * Returns the lower-cased host of a structurally valid endpoint URL.
     *
     * @param string $url candidate endpoint URL, e.g. https://api.polkurier.pl
     *
     * @return string|null the host, or null when the URL does not satisfy the structural rule
     */
    public static function hostOf(string $url): ?string
    {
        return self::parse($url)['host'] ?? null;
    }

    /**
     * Returns the normalised origin (scheme, host and effective port) of a structurally valid
     * endpoint URL, so the deployment policy can compare where a request really goes: the port is
     * part of the destination, and "https://host" and "https://host:443" are the same origin.
     *
     * @param string $url candidate endpoint URL, e.g. https://API.polkurier.pl:443/
     *
     * @return string|null "scheme://host:port" lower-cased, without a trailing host dot (IPv6 hosts keep
     *                     their brackets), or null when the URL does not satisfy the structural rule
     */
    public static function originOf(string $url): ?string
    {
        $parts = self::parse($url);

        return null === $parts ? null : sprintf('%s://%s:%d', $parts['scheme'], rtrim($parts['host'], '.'), $parts['port']);
    }

    /**
     * @return array{scheme: string, host: string, port: int}|null null when the structural rule is violated
     */
    private static function parse(string $url): ?array
    {
        $parts = parse_url($url);
        if (false === $parts) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        $port = $parts['port'] ?? ('https' === $scheme ? 443 : 80);

        if (
            !in_array($scheme, ['http', 'https'], true) ||
            '' === $host ||
            $port < 1 ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['query']) ||
            isset($parts['fragment']) ||
            ('' !== $path && '/' !== $path)
        ) {
            return null;
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }
}
