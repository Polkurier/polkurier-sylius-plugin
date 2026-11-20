<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Domain\Api;

/**
 * Connection data of one Polkurier account in one environment: endpoint URL, login and token.
 *
 * Value object passed to every transport port, so adapters stay stateless and a call can never
 * pick up another channel's account. It validates only the structure of the URL (absolute
 * http(s), host present, no userinfo, query or fragment); whether a host or plain http is allowed
 * is a deployment policy enforced by the HTTP layer right before a client is built.
 *
 * The token is kept out of debug output and the object refuses to be serialized, so it cannot
 * leak through var_dump(), profiler dumps, stack traces or queued messages.
 */
final class ApiProfile
{
    private readonly string $apiUrl;

    private readonly string $host;

    /**
     * @param ApiEnvironment $environment environment the credentials belong to
     * @param string         $apiUrl      absolute endpoint URL, e.g. https://api.polkurier.pl
     * @param string         $login       Polkurier account login (customer number)
     * @param string         $token       API token; never logged or rendered
     *
     * @throws InvalidApiProfileException when a field is empty or the URL is structurally invalid
     */
    public function __construct(
        private readonly ApiEnvironment $environment,
        string $apiUrl,
        private readonly string $login,
        #[\SensitiveParameter]
        private readonly string $token,
    ) {
        $this->host = self::assertUrl($apiUrl);
        $this->apiUrl = rtrim($apiUrl, '/');

        if ('' === trim($login)) {
            throw InvalidApiProfileException::forField('login');
        }
        if ('' === trim($token)) {
            throw InvalidApiProfileException::forField('token');
        }
    }

    public function getEnvironment(): ApiEnvironment
    {
        return $this->environment;
    }

    /** Endpoint URL without a trailing slash; requests are sent to "<url>/". */
    public function getApiUrl(): string
    {
        return $this->apiUrl;
    }

    /** Lower-cased host of the endpoint; the unit rate limits and circuit breaking apply to. */
    public function getHost(): string
    {
        return $this->host;
    }

    public function getLogin(): string
    {
        return $this->login;
    }

    /** Secret token; only the transport adapter may read it, to put it on the wire. */
    public function getToken(): string
    {
        return $this->token;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'environment' => $this->environment->value,
            'apiUrl' => $this->apiUrl,
            'login' => $this->login,
            'token' => '***',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Polkurier API profiles carry secrets and must not be serialized.');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Polkurier API profiles carry secrets and must not be unserialized.');
    }

    private static function assertUrl(string $url): string
    {
        $parts = parse_url($url);
        if (false === $parts) {
            throw InvalidApiProfileException::forField('apiUrl');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        if (
            !in_array($scheme, ['http', 'https'], true) ||
            '' === $host ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['query']) ||
            isset($parts['fragment']) ||
            ('' !== $path && '/' !== $path)
        ) {
            throw InvalidApiProfileException::forField('apiUrl');
        }

        return $host;
    }
}
