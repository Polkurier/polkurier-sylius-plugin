<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Infrastructure\Polkurier\Budget;

use Polkurier\SyliusPlugin\Application\Api\ApiTransport;
use Polkurier\SyliusPlugin\Application\Port\CheckoutClientLimiter;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * CheckoutClientLimiter keyed by the client address of the current request, on a Symfony
 * sliding-window rate limiter shared by all application servers (security audit M-1).
 *
 * The address comes from Request::getClientIp(), so a shop behind a reverse proxy must configure
 * `framework.trusted_proxies`, otherwise every customer shares the proxy's allowance. IPv6 addresses
 * count per /64 (one subscriber usually holds a whole /64) and, in an aggregate limiter, per /56 (a
 * subscriber may rent many /64 inside it, so rotating through them must not multiply the allowance);
 * IPv4-mapped IPv6 addresses count as their IPv4 address, which has no aggregate. The keys hold only a
 * SHA-256 of the normalized address, never the address itself.
 *
 * No limit applies under the `mock` transport (nothing reaches Polkurier) or when no client address
 * is known (console, sub-requests without a main request). When the limiter's storage fails the call
 * is allowed (fail open): the shop's API budget and the shared guard still bound the API calls, and a
 * cache outage must not take pickup points out of the checkout.
 *
 * @internal
 */
final class RateLimiterCheckoutClientLimiter implements CheckoutClientLimiter
{
    /**
     * @param RateLimiterFactory      $limiter        allowance of one client address (IPv4 address or IPv6 /64)
     * @param string                  $transport      configured transport name (`mock` or `http`)
     * @param RateLimiterFactory|null $networkLimiter aggregate allowance of one IPv6 /56; null: none
     */
    public function __construct(
        private readonly RateLimiterFactory $limiter,
        private readonly RequestStack $requests,
        private readonly string $transport,
        private readonly ?RateLimiterFactory $networkLimiter = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function tryConsume(): bool
    {
        if (ApiTransport::isSimulated($this->transport)) {
            return true;
        }

        $clientIp = $this->requests->getMainRequest()?->getClientIp();
        $key = self::keyFor($clientIp);
        if (null === $key) {
            return true;
        }

        try {
            // The /64 allowance goes first, so a refused client does not burn the shared /56 one.
            $accepted = $this->limiter->create($key)->consume()->isAccepted();
            $networkKey = self::networkKeyFor($clientIp);
            if ($accepted && null !== $this->networkLimiter && null !== $networkKey) {
                $accepted = $this->networkLimiter->create($networkKey)->consume()->isAccepted();
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Could not check the checkout client limit; the call is allowed.', ['limiter_exception' => $error::class]);

            return true;
        }

        if (!$accepted) {
            $this->logger->notice('A checkout client reached its limit of Polkurier lookups.');
        }

        return $accepted;
    }

    /**
     * Limiter key of a client address: `ip_` and the SHA-256 of the address normalized to the unit
     * that is counted (IPv4 address or IPv6 /64).
     *
     * @param string|null $clientIp address reported by Request::getClientIp()
     *
     * @return string|null null when no address is known
     */
    public static function keyFor(?string $clientIp): ?string
    {
        if (null === $clientIp || '' === $clientIp) {
            return null;
        }

        return 'ip_' . hash('sha256', self::normalize($clientIp));
    }

    /**
     * Key of the aggregate IPv6 /56 of a client address: `net_` and the SHA-256 of the prefix.
     *
     * @param string|null $clientIp address reported by Request::getClientIp()
     *
     * @return string|null null for IPv4 (and IPv4-mapped) addresses, unparseable ones and no address
     */
    public static function networkKeyFor(?string $clientIp): ?string
    {
        if (null === $clientIp || false === filter_var($clientIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return null;
        }
        $packed = inet_pton($clientIp);
        if (false === $packed || str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return null;
        }

        return 'net_' . hash('sha256', inet_ntop(substr($packed, 0, 7) . str_repeat("\0", 9)) . '/56');
    }

    private static function normalize(string $clientIp): string
    {
        $packed = false === filter_var($clientIp, \FILTER_VALIDATE_IP) ? false : inet_pton($clientIp);
        if (false === $packed) {
            // Not an address Symfony would report; still count it, as written.
            return strtolower($clientIp);
        }
        if (4 === strlen($packed)) {
            return (string) inet_ntop($packed);
        }
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
