<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Connection;

/**
 * Stages of a connection test, in execution order; a failed report names the stage that failed.
 *
 * @internal
 */
enum ConnectionTestStep: string
{
    /** Loading the stored profile (configuration, token decryption). Nothing is sent. */
    case Profile = 'profile';

    /** `heartbeat`: the endpoint is reachable and speaks the API (no credentials sent). */
    case Heartbeat = 'heartbeat';

    /** `test_auth_api`: the API accepts the login and token. */
    case Credentials = 'credentials';
}
