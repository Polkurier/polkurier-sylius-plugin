<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Api;

/**
 * Local reasons for refusing a Polkurier call before anything is sent.
 */
enum ConfigurationProblem: string
{
    /** The channel has no profile for the requested environment (no fallback is attempted). */
    case MissingProfile = 'missing_profile';

    /** The profile URL is not on the host allowlist. */
    case HostNotAllowed = 'host_not_allowed';

    /** The profile URL uses plain http while insecure http is not enabled. */
    case InsecureScheme = 'insecure_scheme';

    /** The shared rate-limit / circuit-breaker store failed; the call is refused (fail closed). */
    case GuardUnavailable = 'guard_unavailable';
}
