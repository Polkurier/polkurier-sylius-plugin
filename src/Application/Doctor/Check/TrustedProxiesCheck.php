<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Doctor\Check;

use Polkurier\SyliusPlugin\Application\Doctor\CheckResult;
use Polkurier\SyliusPlugin\Application\Doctor\CheckStatus;
use Polkurier\SyliusPlugin\Application\Doctor\DiagnosticCheck;
use Symfony\Component\HttpFoundation\Request;

/**
 * Warns when the application trusts no proxy, which makes the checkout client limits unreliable behind one.
 *
 * `checkout.client_lookups` keys its allowance on Request::getClientIp(). Behind a reverse proxy or load balancer
 * without `framework.trusted_proxies` that is the proxy's address, so every customer shares one allowance (and the
 * first burst locks them all out). A shop reached directly needs no proxies, hence a warning, never an error.
 *
 * The check reads Request::getTrustedProxies() at run time: FrameworkBundle copies `framework.trusted_proxies` into
 * it while the kernel boots, console included, whereas the `kernel.trusted_proxies` parameter exists only when
 * trusted headers are configured too. Part of the doctor (`polkurier:diagnose`).
 *
 * @internal
 */
final class TrustedProxiesCheck implements DiagnosticCheck
{
    public const ID = 'checkout.trusted_proxies';

    /**
     * @param \Closure(): list<string>|null $trustedProxies reader of the trusted proxies; null reads Request::getTrustedProxies() (tests inject one)
     */
    public function __construct(private readonly ?\Closure $trustedProxies = null)
    {
    }

    public function run(bool $requireSharedStores): array
    {
        $proxies = null === $this->trustedProxies ? Request::getTrustedProxies() : ($this->trustedProxies)();

        if ([] === $proxies) {
            return [new CheckResult(self::ID, CheckStatus::Warning, 'No trusted proxies are configured (framework.trusted_proxies). Behind a reverse proxy or load balancer the checkout client limits then see only the proxy address and all customers share one allowance; ignore this when the shop is reached directly.')];
        }

        return [new CheckResult(self::ID, CheckStatus::Ok, sprintf('%d trusted prox%s configured; the checkout client limits use the forwarded client address.', count($proxies), 1 === count($proxies) ? 'y' : 'ies'))];
    }
}
