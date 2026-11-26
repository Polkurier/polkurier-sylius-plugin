<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Polkurier\SyliusPlugin\Domain\Api\ApiUrl;

/**
 * Checks the API URL policy: the default endpoints, the extra allowed hosts and the plain-http opt-in.
 *
 * A default URL that is not a valid URL, or is http while `allow_insecure_http` is off, can never be called: error.
 * Extra allowed hosts or the insecure-http flag widen the SSRF allowlist, so they are listed (hosts are not secret) and
 * the flag is a warning.
 *
 * @internal
 */
final class ApiUrlPolicyCheck implements DiagnosticCheck
{
    public const ID = 'api.url_policy';

    /**
     * @param array<string, string> $defaultUrls            default endpoint URL per environment
     * @param list<string>          $additionalAllowedHosts `additional_allowed_hosts`
     * @param bool                  $allowInsecureHttp      `allow_insecure_http`
     */
    public function __construct(
        private readonly array $defaultUrls,
        private readonly array $additionalAllowedHosts,
        private readonly bool $allowInsecureHttp,
    ) {
    }

    public function run(bool $requireSharedStores): array
    {
        $hosts = [];
        foreach ($this->defaultUrls as $environment => $url) {
            $host = ApiUrl::hostOf($url);
            if (null === $host) {
                return [new CheckResult(self::ID, CheckStatus::Error, sprintf('The default %s API URL is not a valid URL; no call to it is allowed.', $environment))];
            }
            if (!$this->allowInsecureHttp && str_starts_with(strtolower($url), 'http://')) {
                return [new CheckResult(self::ID, CheckStatus::Error, sprintf('The default %s API URL uses plain http, which is not allowed (allow_insecure_http is off).', $environment))];
            }
            $hosts[$environment] = $host;
        }

        $message = sprintf('Allowed API hosts: %s.', implode(', ', array_map(
            static fn (string $environment, string $host): string => sprintf('%s=%s', $environment, $host),
            array_keys($hosts),
            $hosts,
        )));
        if ([] !== $this->additionalAllowedHosts) {
            $message .= sprintf(' Additional allowed hosts: %s.', implode(', ', $this->additionalAllowedHosts));
        }
        if ($this->allowInsecureHttp) {
            return [new CheckResult(self::ID, CheckStatus::Warning, $message . ' allow_insecure_http is on: plain http is accepted for the additional hosts; keep it off in production.')];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, $message)];
    }
}
